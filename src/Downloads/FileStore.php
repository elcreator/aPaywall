<?php

namespace Elcreator\aPaywall\Downloads;

/**
 * Where product files are kept, outside the web root. Bind your own implementation to use another
 * store, e.g. an aMount mount.
 */
interface FileStore
{
    /** Bytes of a file, null when it is missing. Paths come from the configuration only. */
    public function size(string $path): ?int;

    /** @return resource|null an open read stream, null when the file is missing */
    public function stream(string $path);
}
