<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Cli;

use EnrolmentSync\Cli\Application;
use EnrolmentSync\Import\ImportBusy;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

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
    #[DataProvider('errors')]
    public function testExplainsAnErrorOnOneLineWithoutAStackTrace(Throwable $error, string $message): void
    {
        $output = fopen('php://memory', 'w+');
        $errors = fopen('php://memory', 'w+');
        self::assertIsResource($output);
        self::assertIsResource($errors);

        $exitCode = new Application(static fn () => throw $error)->run(['create-schema'], $output, $errors);

        self::assertSame(1, $exitCode);
        self::assertSame('', stream_get_contents($output, offset: 0));
        self::assertSame($message, stream_get_contents($errors, offset: 0));
    }

    /**
     * @return iterable<string, array{Throwable, string}>
     */
    public static function errors(): iterable
    {
        yield 'another import' => [
            new ImportBusy('another import is running, try again'),
            "Error: another import is running, try again\n",
        ];
        yield 'a mistake in our own code' => [
            new LogicException('Not planned'),
            'Unexpected error: Not planned (ApplicationTest.php:' . (__LINE__ - 1) . ")\n",
        ];
    }
}
