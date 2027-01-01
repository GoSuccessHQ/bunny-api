<?php

declare(strict_types=1);

namespace GoSuccess\Bunny\Tests\Support;

/**
 * A stream of unknown size that delivers ten bytes and then nothing more,
 * without ever reporting its end. PHP considers every such wrapper seekable.
 */
final class StalledStreamWrapper
{
    private const string DATA = 'first part';

    /** @var resource|null Set by PHP. */
    public mixed $context = null;

    private int $position = 0;

    /**
     * @return resource
     */
    public static function open(): mixed
    {
        if (!\in_array('stalled', stream_get_wrappers(), true)) {
            stream_wrapper_register('stalled', self::class);
        }

        $resource = fopen('stalled://source', 'rb');
        \assert(\is_resource($resource));

        return $resource;
    }

    public function stream_open(): bool
    {
        return true;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr(self::DATA, $this->position, $count);
        $this->position += \strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return false;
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
     * @return array{}
     */
    public function stream_stat(): array
    {
        return [];
    }
}
