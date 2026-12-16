<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Import\Diff;

/**
 * The machine-readable result: exactly {"rows":[...]} and a newline, written row by row.
 */
final readonly class JsonReport
{
    public function __construct(private Output $output)
    {
    }

    public function write(Diff $diff): void
    {
        $separator = '{"rows":[';

        foreach ($diff->rows() as $row) {
            $this->output->write($separator . json_encode(
                ['line' => $row->line, 'action' => $row->action, 'reason' => $row->reason],
                JSON_THROW_ON_ERROR,
            ));
            $separator = ',';
        }

        $this->output->write("]}\n");
    }
}
