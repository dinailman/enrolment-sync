<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use RuntimeException;

/**
 * A request that can't be answered, with a message for the person who made it.
 */
final class ApiError extends RuntimeException
{
    /**
     * @param string $errorCode For programs; the message is for people
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    public function toResponse(): Response
    {
        return Response::json(
            $this->status,
            ['error' => ['code' => $this->errorCode, 'message' => $this->getMessage()]],
            $this->headers,
        );
    }
}
