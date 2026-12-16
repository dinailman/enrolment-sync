<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use RuntimeException;

/**
 * Another import was still running after the longest time we wait.
 */
final class ImportBusy extends RuntimeException
{
}
