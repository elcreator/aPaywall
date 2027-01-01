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
        $time = $file === null ? false : filemtime($file);

        return $time === false ? null : (string) $time;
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
