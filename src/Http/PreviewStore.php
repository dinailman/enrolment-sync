<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use RuntimeException;

/**
 * Keeps uploads and their previews for a day, because they hold names and emails.
 */
final readonly class PreviewStore
{
    public const int MAX_AGE_IN_HOURS = 24;

    private const string ID = '/\A[0-9a-f]{32}\z/';

    public function __construct(private string $folder)
    {
    }

    /**
     * Stores the upload as a new preview, and deletes the expired ones.
     */
    public function create(Upload $upload): Preview
    {
        $this->deleteExpired();
        // There is no login, so an id must be impossible to guess: 128 random bits.
        $id = bin2hex(random_bytes(16));
        $folder = "{$this->folder}/{$id}";
        $preview = new Preview($id, $folder);

        if (!mkdir($folder, 0700, true) || !rename($upload->path, $preview->sourcePath())) {
            throw new RuntimeException("Could not store the upload in {$folder}");
        }

        return $preview;
    }

    public function find(string $id): ?Preview
    {
        // The id becomes part of a path, so nothing but our own format may get through.
        if (preg_match(self::ID, $id) !== 1) {
            return null;
        }

        $folder = "{$this->folder}/{$id}";
        $preview = new Preview($id, $folder);

        return $preview->details() === null || self::isExpired($folder) ? null : $preview;
    }

    private function deleteExpired(): void
    {
        foreach (glob("{$this->folder}/*", GLOB_ONLYDIR) ?: [] as $folder) {
            if (preg_match(self::ID, basename($folder)) === 1 && self::isExpired($folder)) {
                new Preview(basename($folder), $folder)->delete();
            }
        }
    }

    private static function isExpired(string $folder): bool
    {
        // The folder's own time, so that an upload whose preview never finished expires too.
        return filemtime($folder) <= time() - self::MAX_AGE_IN_HOURS * 3600;
    }
}
