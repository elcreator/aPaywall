<?php

/** docs/configuration.md names every config key and every environment variable the package reads. */

/**
 * Flattened dot keys. A section (an associative array with at least one scalar) is walked into; lists,
 * empty arrays and maps of arrays (levels, products, ads.slots, from_levels) are one option.
 *
 * @return string[]
 */
function pwConfigKeys(array $config, string $prefix = ''): array
{
    $keys = [];
    foreach ($config as $key => $value) {
        $name = $prefix . $key;
        $isSection = is_array($value) && $value !== [] && !array_is_list($value)
            && array_filter($value, static fn ($v): bool => !is_array($v)) !== [];
        if ($isSection) {
            array_push($keys, ...pwConfigKeys($value, $name . '.'));
        } else {
            $keys[] = $name;
        }
    }

    return $keys;
}

function pwConfigDoc(): string
{
    $file = pwPath('docs/configuration.md');

    return is_file($file) ? (string) file_get_contents($file) : '';
}

it('documents every key of config/aPaywall.php', function () {
    $doc = pwConfigDoc();
    $keys = pwConfigKeys(require pwPath('config/aPaywall.php'));

    expect($keys)->not->toBeEmpty();
    $missing = array_values(array_filter($keys, static fn (string $k): bool => !str_contains($doc, '`' . $k . '`')));
    expect($missing)->toBe([]);
});

it('documents every environment variable read by the package', function () {
    $doc = pwConfigDoc();
    $names = [];
    foreach (['config', 'src'] as $dir) {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(pwPath($dir), FilesystemIterator::SKIP_DOTS));
        foreach ($items as $item) {
            if ($item->isFile() && $item->getExtension() === 'php') {
                preg_match_all('/\b(?:env|getenv)\(\s*[\'"]([A-Z0-9_]+)[\'"]/', (string) file_get_contents($item->getPathname()), $m);
                array_push($names, ...$m[1]);
            }
        }
    }
    $names = array_values(array_unique($names));

    expect($names)->not->toBeEmpty();
    $missing = array_values(array_filter($names, static fn (string $n): bool => !str_contains($doc, '`' . $n . '`')));
    expect($missing)->toBe([]);
});

it('links the configuration reference from the README', function () {
    expect((string) file_get_contents(pwPath('README.md')))->toContain('docs/configuration.md');
});
