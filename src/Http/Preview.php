<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use RuntimeException;

/**
 * One uploaded file with its preview, kept in a folder of its own.
 */
final readonly class Preview
{
    private const string DETAILS = 'details.json';

    public function __construct(public string $id, private string $folder)
    {
    }

    public function sourcePath(): string
    {
        return "{$this->folder}/source.csv";
    }

    /**
     * Written last, so a preview without details is not finished.
     *
     * @param array<string, mixed> $details
     */
    public function saveDetails(array $details): void
    {
        $this->saveList(self::DETAILS, [$details]);
    }

    /**
     * @return array<string, mixed>|null Null when there is no finished preview
     */
    public function details(): ?array
    {
        return is_file("{$this->folder}/" . self::DETAILS) ? $this->list(self::DETAILS)->current() : null;
    }

    /**
     * Writes one JSON object per line, so that a long list never has to fit in memory.
     *
     * @param iterable<array<string, mixed>> $items
     */
    public function saveList(string $name, iterable $items): void
    {
        $file = fopen("{$this->folder}/{$name}", 'wb');

        foreach ($items as $item) {
            $json = json_encode($item, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";

            if ($file === false || fwrite($file, $json) !== strlen($json)) {
                throw new RuntimeException("Could not write {$name} of preview {$this->id}");
            }
        }
    }

    /**
     * @return \Generator<int, array<string, mixed>>
     */
    public function list(string $name): \Generator
    {
        $file = fopen("{$this->folder}/{$name}", 'rb');

        while ($file !== false && ($json = fgets($file)) !== false) {
            yield json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        }
    }

    public function delete(): void
    {
        array_map(unlink(...), glob("{$this->folder}/*") ?: []);
        rmdir($this->folder);
    }
}
