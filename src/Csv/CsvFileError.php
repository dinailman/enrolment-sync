<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

use RuntimeException;

/**
 * The file as a whole can't be imported.
 */
final class CsvFileError extends RuntimeException
{
}
