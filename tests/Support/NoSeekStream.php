<?php

/** A stream that cannot seek, like the HTTP stream of an S3 object. */
final class NoSeekStream
{
    public static string $content = '';

    public $context;

    private int $at = 0;

    /** @return resource */
    public static function open(string $content)
    {
        self::$content = $content;
        in_array('noseek', stream_get_wrappers(), true) || stream_wrapper_register('noseek', self::class);

        return fopen('noseek://file', 'rb');
    }

    public function stream_open(): bool
    {
        return true;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr(self::$content, $this->at, $count);
        $this->at += strlen($chunk);

        return $chunk;
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        return false;
    }

    public function stream_eof(): bool
    {
        return $this->at >= strlen(self::$content);
    }

    public function stream_stat(): array
    {
        return [];
    }
}
