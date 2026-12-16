<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use RuntimeException;

/**
 * The output can't be written: the disk is full, or nobody reads it any more, as after `| head`.
 */
final class OutputError extends RuntimeException
{
}
