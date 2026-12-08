<?php

namespace Elcreator\aPaywall\Downloads;

use Illuminate\Contracts\Filesystem\Filesystem;

/** Files on a Laravel filesystem disk, e.g. one an aMount mount provides. */
final class DiskFileStore implements FileStore
{
    /** @param Filesystem|\Closure(): Filesystem $disk */
    public function __construct(private Filesystem|\Closure $disk)
    {
    }

    public function size(string $path): ?int
    {
        try {
            return $this->disk()->exists($path) ? (int) $this->disk()->size($path) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function stream(string $path)
    {
        try {
            $stream = $this->disk()->exists($path) ? $this->disk()->readStream($path) : null;
        } catch (\Throwable) {
            return null;
        }

        return is_resource($stream) ? $stream : null;
    }

    private function disk(): Filesystem
    {
        return $this->disk instanceof \Closure ? ($this->disk = ($this->disk)()) : $this->disk;
    }
}
