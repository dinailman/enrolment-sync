<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use Closure;

final readonly class Response
{
    /**
     * @param array<string, string> $headers
     * @param Closure(): void $body Prints the body
     */
    private function __construct(
        public int $status,
        public array $headers,
        private Closure $body,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $headers
     */
    public static function json(int $status, array $data, array $headers = []): self
    {
        // Values from a file are checked before they get here. Substituting is the safety net.
        $json = json_encode(
            $data,
            JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        $headers = ['Content-Type' => 'application/json'] + $headers;

        return new self($status, $headers, static function () use ($json): void {
            echo $json, "\n";
        });
    }

    /**
     * @param Closure(resource): void $write
     */
    public static function csvDownload(string $name, Closure $write): self
    {
        return new self(200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => "attachment; filename=\"{$name}\"",
        ], static function () use ($write): void {
            $write(fopen('php://output', 'wb'));
        });
    }

    public function send(): void
    {
        http_response_code($this->status);

        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }

        ($this->body)();
    }
}
