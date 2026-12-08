<?php

/** Every JSON file of the package parses, composer accepts composer.json (offline) and reports the version. */

function pwJsonFiles(): array
{
    $files = [];
    $items = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator(pwPath(), FilesystemIterator::SKIP_DOTS),
        static fn (SplFileInfo $file): bool => !in_array($file->getFilename(), ['.git', 'vendor', 'tmp', 'node_modules', '.phpunit.cache'], true),
    ));

    foreach ($items as $item) {
        if ($item->isFile() && str_ends_with($item->getFilename(), '.json')) {
            $files[] = $item->getPathname();
        }
    }

    return $files;
}

it('has only valid JSON files', function () {
    $files = pwJsonFiles();

    expect($files)->not->toBeEmpty();
    foreach ($files as $file) {
        expect(json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR))->toBeArray();
    }
});

it('declares the namespace and provider composer will load', function () {
    $composer = json_decode((string) file_get_contents(pwPath('composer.json')), true, 512, JSON_THROW_ON_ERROR);

    expect($composer['autoload']['psr-4'])->toBe(['Elcreator\\aPaywall\\' => 'src/'])
        ->and($composer['extra']['laravel']['providers'])->toBe([Elcreator\aPaywall\aPaywallServiceProvider::class])
        ->and(class_exists($composer['extra']['laravel']['providers'][0]))->toBeTrue();
});

it('passes composer validate when composer is installed', function () {
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    exec('composer --version 2>' . $null, $out, $found);

    if ($found !== 0) {
        $this->markTestSkipped('composer is not installed');
    }

    $previous = getenv('COMPOSER_DISABLE_NETWORK');
    putenv('COMPOSER_DISABLE_NETWORK=1');
    exec('composer validate --no-check-publish --no-check-lock --no-interaction --working-dir=' . escapeshellarg(pwPath()) . ' 2>&1', $output, $code);
    putenv($previous === false ? 'COMPOSER_DISABLE_NETWORK' : 'COMPOSER_DISABLE_NETWORK=' . $previous);

    expect($code)->toBe(0, implode("\n", $output));
});

it('reports the version composer installed, dev outside composer', function () {
    $package = Elcreator\aPaywall\aPaywallServiceProvider::PACKAGE;

    // CI installs the package into the core the suite borrows; a local checkout has it from source only.
    if (Composer\InstalledVersions::isInstalled($package)) {
        expect(Elcreator\aPaywall\aPaywallServiceProvider::version())->toBe(Composer\InstalledVersions::getPrettyVersion($package));

        return;
    }

    expect(Elcreator\aPaywall\aPaywallServiceProvider::version())->toBe('dev');

    $installed = APAYWALL_EVO_CORE . '/vendor/composer/installed.php';
    if (!is_file($installed)) {
        return;
    }

    $data = require $installed;
    $data['versions'][$package] = ['pretty_version' => '0.1.5', 'version' => '0.1.5.0', 'reference' => null, 'type' => 'library', 'install_path' => pwPath(), 'aliases' => [], 'dev_requirement' => false];

    try {
        Composer\InstalledVersions::reload($data);
        expect(Elcreator\aPaywall\aPaywallServiceProvider::version())->toBe('0.1.5');
    } finally {
        Composer\InstalledVersions::reload(require $installed);
    }
});
