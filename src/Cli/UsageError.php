<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use RuntimeException;

/**
 * The command was called with invalid arguments.
 */
final class UsageError extends RuntimeException
{
}
