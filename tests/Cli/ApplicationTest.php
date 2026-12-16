<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Cli;

use EnrolmentSync\Cli\Application;
use LogicException;
use PHPUnit\Framework\TestCase;

final class ApplicationTest extends TestCase
{
    public function testSaysSoWhenTheOutputCannotBeWritten(): void
    {
        $fullDisk = fopen('/dev/full', 'w');
        $errors = fopen('php://memory', 'w+');
        self::assertIsResource($fullDisk);
        self::assertIsResource($errors);

        $exitCode = new Application(static fn () => throw new LogicException('Not needed'))
            ->run(['--help'], $fullDisk, $errors);

        self::assertSame(1, $exitCode);
        self::assertSame(
            "Error: The output could not be written completely\n",
            stream_get_contents($errors, offset: 0),
        );
    }
}
