<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

final readonly class SyncResult
{
    public function __construct(
        public int $exitCode,
        public string $stdout,
        public string $stderr,
    ) {
    }
}
