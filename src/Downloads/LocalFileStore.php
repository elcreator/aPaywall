<?php

namespace Elcreator\aPaywall\Downloads;

/** Files in a directory; a path resolving outside it (a link, `..`) counts as missing. */
final class LocalFileStore implements VersionedFileStore
{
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
     * changed just now could change again within the same one: its content decides until then.
     */
    public static function fileVersion(string $file): ?string
    {
        clearstatcache(true, $file);
        $stat = @stat($file);

        if ($stat === false) {
            return null;
        }

        if (max($stat['mtime'], $stat['ctime']) >= time() - 2) {
            $hash = @hash_file('sha256', $file);

            return $hash === false ? null : 'sha256:' . $hash;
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
