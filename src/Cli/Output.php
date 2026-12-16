<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

final readonly class Output
{
    /**
     * @param resource $stream
     */
    public function __construct(private mixed $stream)
    {
    }

    public function write(string $text): void
    {
        // The @ hides PHP's own notice, because the error below replaces it.
        if (@fwrite($this->stream, $text) === false) {
            throw new OutputError('The output could not be written completely');
        }
    }
}
