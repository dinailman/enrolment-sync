<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

/**
 * A file that fails partway. PHP calls these methods when it opens a brokendisk:// address.
 *
 * It fails like a real disk: after a read error, PHP says that the end of the file was reached.
 */
final class BrokenDisk
{
    private static string $content = '';
    private static int $failsAt = 0;

    /** @var resource|null Set by PHP */
    public $context;

    private int $position = 0;

    /**
     * @return string The path to open
     */
    public static function file(string $content, int $failsAt): string
    {
        [self::$content, self::$failsAt] = [$content, $failsAt];

        if (!in_array('brokendisk', stream_get_wrappers(), true)) {
            stream_wrapper_register('brokendisk', self::class);
        }

        return 'brokendisk://file.csv';
    }

    // phpcs:disable PSR1.Methods.CamelCapsMethodName -- PHP prescribes these names.

    public function stream_open(): bool
    {
        return true;
    }

    public function stream_read(int $count): string
    {
        $data = substr(self::$content, $this->position, min($count, self::$failsAt - $this->position));
        $this->position += strlen($data);

        return $data;
    }

    public function stream_eof(): bool
    {
        return $this->position >= self::$failsAt;
    }

    public function stream_seek(int $offset): bool
    {
        $this->position = $offset;

        return true;
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return $this->url_stat();
    }

    /**
     * @return array<string, int>
     */
    public function url_stat(): array
    {
        // A regular file that everyone may read.
        return ['mode' => 0100444, 'size' => strlen(self::$content)];
    }
}
