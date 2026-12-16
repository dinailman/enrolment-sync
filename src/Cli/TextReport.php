<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Import\Action;
use EnrolmentSync\Import\Diff;
use EnrolmentSync\Import\Removal;

/**
 * The result for people to read.
 */
final readonly class TextReport
{
    /**
     * @param bool $applied Whether the changes were made, or only previewed
     */
    public function __construct(private Output $output, private bool $applied)
    {
    }

    public function write(Diff $diff, string $file): void
    {
        $name = basename($file);
        $this->writeWarning($diff);
        $this->line($this->applied ? "Imported {$name}." : "Dry run of {$name}. Nothing was written.");
        $this->writeCounts($diff);
        $this->writeUpdates($diff);
        $this->writeRejectedRows($diff);
        $this->writeRemovals($diff);
    }

    public function writeWarning(Diff $diff): void
    {
        $warning = $diff->olderFileWarning();

        if ($warning !== null) {
            $this->line("WARNING: {$warning}");
            $this->line('');
        }
    }

    public function writeRemovals(Diff $diff): void
    {
        $counts = $diff->removalCounts();

        $this->heading($this->applied ? 'Removed' : 'Will be removed', $counts['removed']);

        foreach ($diff->removals() as $removal) {
            if ($removal->skippedBecause === null) {
                $this->line('  ' . self::describe($removal));
            }
        }

        $this->heading('Removals skipped', $counts['skipped']);

        foreach ($diff->removals() as $removal) {
            if ($removal->skippedBecause !== null) {
                $this->line('  ' . self::describe($removal) . ": {$removal->skippedBecause}");
            }
        }
    }

    private function writeCounts(Diff $diff): void
    {
        $counts = $diff->counts();

        $this->heading('Rows', array_sum(array_map(array_sum(...), $counts)));

        foreach (Action::cases() as $action) {
            foreach ($counts[$action->value] ?? [] as $reason => $count) {
                $this->line(sprintf('  %-9s  %-21s  %7d', $action->value, $reason, $count));
            }
        }
    }

    private function writeUpdates(Diff $diff): void
    {
        $this->heading('Updated rows', array_sum($diff->counts()[Action::Update->value] ?? []));

        foreach ($diff->rows(Action::Update) as $row) {
            $this->line("  line {$row->line}: " . ($row->changes === ['source_updated_at'] ? 'only ' : '')
                . implode(', ', $row->changes));
        }
    }

    private function writeRejectedRows(Diff $diff): void
    {
        $counts = $diff->counts();

        $this->heading(
            'Skipped and conflict rows',
            array_sum($counts[Action::Skip->value] ?? []) + array_sum($counts[Action::Conflict->value] ?? []),
        );

        foreach ($diff->rows(Action::Skip, Action::Conflict) as $row) {
            $this->line("  line {$row->line}: {$row->action->value}, {$row->reason->value}: {$row->problem}");
        }
    }

    private static function describe(Removal $removal): string
    {
        return "{$removal->email}, {$removal->courseCode}, {$removal->role->value}";
    }

    private function heading(string $title, int $count): void
    {
        $this->line('');
        $this->line("{$title}: {$count}");
    }

    /**
     * Values from the file must not be able to start a new line or send codes to the terminal.
     */
    private function line(string $text): void
    {
        $this->output->write(preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]/u', '�', mb_scrub($text, 'UTF-8')) . "\n");
    }
}
