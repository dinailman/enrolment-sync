<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

final readonly class HttpResult
{
    public function __construct(
        public int $status,
        public string $contentType,
        public string $body,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function json(): array
    {
        return json_decode($this->body, true, flags: JSON_THROW_ON_ERROR);
    }
}
