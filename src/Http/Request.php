<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

final readonly class Request
{
    /**
     * @param array<array-key, mixed> $query
     * @param bool $bodyTooLarge PHP throws away a body over post_max_size, so it has to be checked separately
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $query = [],
        public ?Upload $file = null,
        public bool $bodyTooLarge = false,
    ) {
    }

    public static function fromGlobals(): self
    {
        $file = $_FILES['file'] ?? null;

        return new self(
            $_SERVER['REQUEST_METHOD'],
            (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH),
            $_GET,
            is_array($file) && is_string($file['tmp_name'])
                ? new Upload($file['tmp_name'], $file['name'], $file['error'])
                : null,
            (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > ini_parse_quantity((string) ini_get('post_max_size')),
        );
    }
}
