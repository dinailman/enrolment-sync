<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use RuntimeException;

final readonly class PreviewStore
{
    public function __construct(private string $folder)
    {
    }

    public function create(Upload $upload): Preview
    {
        $id = bin2hex(random_bytes(16));
        $folder = "{$this->folder}/{$id}";
        $preview = new Preview($id, $folder);

        if (!mkdir($folder, 0700, true) || !rename($upload->path, $preview->sourcePath())) {
            throw new RuntimeException("Could not store the upload in {$folder}");
        }

        return $preview;
    }

    public function find(string $id): ?Preview
    {
        // The id becomes part of a path, so nothing but our own format may get through.
        if (preg_match('/\A[0-9a-f]{32}\z/', $id) !== 1) {
            return null;
        }

        $preview = new Preview($id, "{$this->folder}/{$id}");

        return $preview->details() === null ? null : $preview;
    }
}
