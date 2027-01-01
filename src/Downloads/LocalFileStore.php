<?php

namespace Elcreator\aPaywall\Downloads;

/** Files in a directory; a path resolving outside it (a link, `..`) counts as missing. */
final class LocalFileStore implements VersionedFileStore
{
    /** Test seam. */
    public static int $settleSeconds = 2;

    public function __construct(private readonly string $root)
    {
    }

    public function size(string $path): ?int
    {
        $file = $this->resolve($path);

        return $file === null ? null : (int) filesize($file);
    }

    public function stream(string $path)
    {
        $file = $this->resolve($path);
        $handle = $file === null ? false : fopen($file, 'rb');

        return $handle === false ? null : $handle;
    }

    public function version(string $path): ?string
    {
        $file = $this->resolve($path);

        return $file === null ? null : self::fileVersion($file);
    }

    /**
     * The change time also moves when a copy keeps the old modification time. Times are whole seconds, so a file
     * changed just now could change again within the same one: it has no version until then.
     */
    public static function fileVersion(string $file): ?string
    {
        // Windows has no change time (`ctime` is the creation time): there the content is read.
        if (PHP_OS_FAMILY === 'Windows') {
            return @hash_file('sha256', $file) ?: null;
        }

        clearstatcache(true, $file);
        $stat = @stat($file);

        if ($stat === false || max($stat['mtime'], $stat['ctime']) > time() - self::$settleSeconds) {
            return null;
        }

        return implode(':', [$stat['mtime'], $stat['ctime'], $stat['ino']]);
    }

    private function resolve(string $path): ?string
    {
        $root = realpath($this->root);
        $file = $root === false ? false : realpath($root . DIRECTORY_SEPARATOR . ltrim($path, '/'));

        if ($root === false || $file === false || !is_file($file) || !is_readable($file)) {
            return null;
        }

        $root = rtrim(str_replace('\\', '/', $root), '/') . '/';

        return str_starts_with(str_replace('\\', '/', $file), $root) ? $file : null;
    }
}
