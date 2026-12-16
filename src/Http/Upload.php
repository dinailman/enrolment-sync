<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

final readonly class Upload
{
    /**
     * @param string $path Where PHP stored the upload for now
     * @param string $name The file name that the client sent
     * @param int $error One of PHP's UPLOAD_ERR_ constants
     */
    public function __construct(
        public string $path,
        public string $name,
        public int $error,
    ) {
    }
}
