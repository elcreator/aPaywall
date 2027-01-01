<?php

namespace Elcreator\aPaywall\Downloads;

/**
 * A store that can tell whether a file changed, so an interrupted download can go on. Without it
 * every download starts from the first byte.
 */
interface VersionedFileStore extends FileStore
{
    /** Any text that changes with the content of the file, e.g. its modification time; null when unknown. */
    public function version(string $path): ?string;
}
