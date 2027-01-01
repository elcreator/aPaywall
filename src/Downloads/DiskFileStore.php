<?php

namespace Elcreator\aPaywall\Downloads;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use League\Flysystem\ChecksumProvider;
use League\Flysystem\Local\LocalFilesystemAdapter;

/** Files on a Laravel filesystem disk, e.g. S3. */
final class DiskFileStore implements VersionedFileStore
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

    public function version(string $path): ?string
    {
        $disk = $this->disk();

        try {
            $adapter = $disk instanceof FilesystemAdapter ? $disk->getAdapter() : null;

            if ($adapter instanceof LocalFilesystemAdapter) {
                return LocalFileStore::fileVersion($disk->path($path));
            }

            // S3 answers with the object's ETag. Flysystem would read the whole file for a store without checksums,
            // and a modification time in seconds alone cannot tell two quick updates apart.
            $checksum = $adapter instanceof ChecksumProvider ? $disk->checksum($path) : false;
        } catch (\Throwable) {
            return null;
        }

        return is_string($checksum) && $checksum !== '' ? $checksum : null;
    }

    private function disk(): Filesystem
    {
        return $this->disk instanceof \Closure ? ($this->disk = ($this->disk)()) : $this->disk;
    }
}
