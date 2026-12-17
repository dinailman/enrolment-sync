<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use Closure;
use EnrolmentSync\Csv\CsvFileError;
use EnrolmentSync\Csv\EnrolmentCsvReader;
use EnrolmentSync\Database\ConfigurationError;
use EnrolmentSync\Import\Action;
use EnrolmentSync\Import\Diff;
use EnrolmentSync\Import\DiffChanged;
use EnrolmentSync\Import\ImportBusy;
use EnrolmentSync\Import\Importer;
use EnrolmentSync\Import\Reason;
use EnrolmentSync\Import\Removal;
use EnrolmentSync\Import\RowResult;
use Pdo\Pgsql;
use PDOException;
use Throwable;

final readonly class Api
{
    private const string ROWS = 'rows.ndjson';
    private const string REMOVALS = 'removals.ndjson';
    private const int DEFAULT_PER_PAGE = 50;
    private const int MAX_PER_PAGE = 500;

    /**
     * @param Closure(): Pgsql $connect
     */
    public function __construct(
        private Closure $connect,
        private PreviewStore $previews,
        private int $maxWaitInSeconds = 30,
    ) {
    }

    public function handle(Request $request): Response
    {
        try {
            return $this->route($request);
        } catch (Throwable $error) {
            return self::explain($error)->toResponse();
        }
    }

    private function route(Request $request): Response
    {
        $pattern = '~\A/api/previews/([^/]+)/(rows|removals|rejects\.csv|apply)\z~';

        if (preg_match($pattern, $request->path, $match) !== 1 && $request->path !== '/api/previews') {
            throw new ApiError(404, 'not_found', 'There is nothing at this address');
        }

        $action = $match[2] ?? 'create';
        $method = in_array($action, ['create', 'apply'], true) ? 'POST' : 'GET';

        if ($request->method !== $method) {
            throw new ApiError(405, 'method_not_allowed', "Use {$method} for this address", ['Allow' => $method]);
        }

        if ($action === 'create') {
            return $this->createPreview($request);
        }

        $preview = $this->previews->find($match[1])
            ?? throw new ApiError(404, 'preview_not_found', sprintf(
                'This preview does not exist or has expired. Previews are kept for %d hours. Upload the file again',
                PreviewStore::MAX_AGE_IN_HOURS,
            ));

        return match ($action) {
            'rows' => Response::json(200, $this->rowsPage($preview, $request->query)),
            'removals' => Response::json(200, $this->removalsPage($preview, $request->query)),
            'rejects.csv' => $this->rejects($preview),
            'apply' => $this->apply($preview),
        };
    }

    private function createPreview(Request $request): Response
    {
        $upload = self::requireUpload($request);
        $importer = $this->importer();
        $preview = $this->previews->create($upload);
        $finished = false;

        try {
            $importer->preview($preview->sourcePath(), static function (Diff $diff) use ($preview, $upload): void {
                $preview->saveList(self::ROWS, self::describeRows($diff));
                $preview->saveList(self::REMOVALS, self::describeRemovals($diff));
                $preview->saveDetails([
                    'file_name' => basename($upload->name),
                    'sha256' => hash_file('sha256', $preview->sourcePath()),
                    'fingerprint' => $diff->fingerprint(),
                    'summary' => self::summarise($diff),
                ]);
            });
            $finished = true;
        } finally {
            if (!$finished) {
                $preview->delete();
            }
        }

        $details = (array) $preview->details();

        return Response::json(201, [
            'id' => $preview->id,
            'file_name' => $details['file_name'],
            ...$details['summary'],
            'rows' => $this->rowsPage($preview, []),
        ]);
    }

    private function apply(Preview $preview): Response
    {
        $details = self::requireUnchangedFile($preview);
        $summary = [];
        $this->importer()->apply(
            $preview->sourcePath(),
            static function (Diff $diff) use (&$summary): void {
                $summary = self::summarise($diff);
            },
            $details['file_name'],
            $details['fingerprint'],
        );

        return Response::json(200, ['applied' => true, 'file_name' => $details['file_name'], ...$summary]);
    }

    private function rejects(Preview $preview): Response
    {
        self::requireUnchangedFile($preview);

        return Response::csvDownload('rejects.csv', static function ($output) use ($preview): void {
            $rejects = (static function () use ($preview): iterable {
                foreach ($preview->list(self::ROWS) as $row) {
                    if (in_array($row['action'], [Action::Skip->value, Action::Conflict->value], true)) {
                        yield $row;
                    }
                }
            })();
            RejectsCsv::write($output, new EnrolmentCsvReader($preview->sourcePath()), $rejects);
        });
    }

    /**
     * @param array<array-key, mixed> $query
     * @return array<string, mixed>
     */
    private function rowsPage(Preview $preview, array $query): array
    {
        $action = self::choice($query, 'action', array_column(Action::cases(), 'value'));
        $reason = self::choice($query, 'reason', array_column(Reason::cases(), 'value'));
        $matches = static fn (array $item): bool => ($action === null || $item['action'] === $action)
            && ($reason === null || $item['reason'] === $reason);
        $counts = array_filter(((array) $preview->details())['summary']['counts'], $matches);

        return self::page($preview->list(self::ROWS), $matches, array_sum(array_column($counts, 'count')), $query);
    }

    /**
     * @param array<array-key, mixed> $query
     * @return array<string, mixed>
     */
    private function removalsPage(Preview $preview, array $query): array
    {
        $counts = ((array) $preview->details())['summary']['removals'];
        $status = self::choice($query, 'status', array_keys($counts));
        $matches = static fn (array $item): bool => $status === null
            || ($item['skipped_because'] === null) === ($status === 'removed');

        return self::page(
            $preview->list(self::REMOVALS),
            $matches,
            $status === null ? array_sum($counts) : $counts[$status],
            $query,
        );
    }

    /**
     * @param iterable<array<string, mixed>> $items
     * @param Closure(array<string, mixed>): bool $matches
     * @param array<array-key, mixed> $query
     * @return array<string, mixed>
     */
    private static function page(iterable $items, Closure $matches, int $total, array $query): array
    {
        $page = self::number($query, 'page', 1, PHP_INT_MAX);
        $perPage = self::number($query, 'per_page', self::DEFAULT_PER_PAGE, self::MAX_PER_PAGE);
        $found = [];

        if (($page - 1) * $perPage < $total) {
            $skip = ($page - 1) * $perPage;

            foreach ($items as $item) {
                if (!$matches($item) || $skip-- > 0) {
                    continue;
                }

                $found[] = $item;

                if (count($found) === $perPage) {
                    break;
                }
            }
        }

        return ['items' => $found, 'page' => $page, 'per_page' => $perPage, 'total' => $total];
    }

    private function importer(): Importer
    {
        try {
            return new Importer(($this->connect)(), $this->maxWaitInSeconds);
        } catch (PDOException $error) {
            error_log((string) $error);

            throw new ApiError(503, 'database_unavailable', "The database can't be reached. Try again later");
        }
    }

    private static function requireUpload(Request $request): Upload
    {
        $error = $request->file?->error;

        if ($request->bodyTooLarge || in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            $limit = ini_get('upload_max_filesize');

            throw new ApiError(413, 'file_too_large', "The file is larger than the limit of {$limit}");
        }

        if ($request->file === null || $error === UPLOAD_ERR_NO_FILE) {
            throw new ApiError(400, 'file_missing', 'Send the CSV as a multipart field named "file"');
        }

        if ($error !== UPLOAD_ERR_OK) {
            throw new ApiError(400, 'upload_failed', 'The upload did not arrive completely. Try again');
        }

        return $request->file;
    }

    /**
     * @return array<string, mixed> The details of the preview
     */
    private static function requireUnchangedFile(Preview $preview): array
    {
        $details = (array) $preview->details();
        $path = $preview->sourcePath();

        if (!is_file($path) || hash_file('sha256', $path) !== $details['sha256']) {
            throw new ApiError(409, 'file_changed', 'the uploaded file changed since your preview, preview again');
        }

        return $details;
    }

    /**
     * @param array<array-key, mixed> $query
     * @param list<string> $allowed
     */
    private static function choice(array $query, string $name, array $allowed): ?string
    {
        $value = $query[$name] ?? null;

        return $value === null || in_array($value, $allowed, true)
            ? $value
            : throw new ApiError(400, 'invalid_parameter', "{$name} must be one of: " . implode(', ', $allowed));
    }

    /**
     * @param array<array-key, mixed> $query
     */
    private static function number(array $query, string $name, int $default, int $max): int
    {
        $options = ['options' => ['min_range' => 1, 'max_range' => $max]];
        $value = filter_var($query[$name] ?? $default, FILTER_VALIDATE_INT, $options);

        return $value !== false ? $value : throw new ApiError(
            400,
            'invalid_parameter',
            "{$name} must be a whole number from 1" . ($max === PHP_INT_MAX ? '' : " to {$max}"),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function summarise(Diff $diff): array
    {
        $counts = [];

        foreach ($diff->counts() as $action => $reasons) {
            foreach ($reasons as $reason => $count) {
                $counts[] = ['action' => $action, 'reason' => $reason, 'count' => $count];
            }
        }

        return [
            'warning' => $diff->olderFileWarning(),
            'total' => array_sum(array_column($counts, 'count')),
            'counts' => $counts,
            'removals' => $diff->removalCounts(),
        ];
    }

    /**
     * @return iterable<array<string, mixed>>
     */
    private static function describeRows(Diff $diff): iterable
    {
        /** @var RowResult $row */
        foreach ($diff->rows() as $row) {
            yield [
                'line' => $row->line,
                'action' => $row->action->value,
                'reason' => $row->reason->value,
                'name' => $row->name,
                'email' => $row->email,
                'course_code' => $row->courseCode,
                'role' => $row->role?->value,
                'changes' => $row->changes,
                'problem' => $row->problem,
            ];
        }
    }

    /**
     * @return iterable<array<string, mixed>>
     */
    private static function describeRemovals(Diff $diff): iterable
    {
        /** @var Removal $removal */
        foreach ($diff->removals() as $removal) {
            yield [
                'email' => $removal->email,
                'course_code' => $removal->courseCode,
                'role' => $removal->role->value,
                'skipped_because' => $removal->skippedBecause,
            ];
        }
    }

    private static function explain(Throwable $error): ApiError
    {
        if ($error instanceof ApiError) {
            return $error;
        }

        if ($error instanceof CsvFileError) {
            return new ApiError(422, 'invalid_file', $error->getMessage());
        }

        if ($error instanceof DiffChanged) {
            return new ApiError(409, 'preview_outdated', $error->getMessage());
        }

        if ($error instanceof ImportBusy) {
            return new ApiError(503, 'import_busy', $error->getMessage(), ['Retry-After' => '30']);
        }

        error_log((string) $error);

        return $error instanceof ConfigurationError
            ? new ApiError(500, 'not_set_up', $error->getMessage())
            : new ApiError(500, 'internal_error', 'Something went wrong on the server. Its log says what');
    }
}
