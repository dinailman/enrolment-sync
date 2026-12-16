<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use RuntimeException;

/**
 * The import would no longer do what was previewed.
 */
final class DiffChanged extends RuntimeException
{
}
