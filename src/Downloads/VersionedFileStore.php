<?php

namespace Elcreator\aPaywall\Downloads;

/**
 * A store that can tell whether a file changed, so an interrupted download can go on. Without it
 * every download starts from the first byte.
 */
interface VersionedFileStore extends FileStore
{
    /**
     * Any text that changes with every change of the content, e.g. a checksum; null when unknown. A modification time in
     * seconds alone is not enough: a resume would join the parts of two files.
     */
    public function version(string $path): ?string;
}
