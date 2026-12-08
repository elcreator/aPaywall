<?php

/**
 * Borrowed-core autoloading for the Pest bootstrap.
 *
 * aPaywall has no vendor directory of its own in this checkout: the suite borrows an Evolution CMS
 * core's autoloader (Illuminate, Pest) from `EVO_CORE_PATH_TEST` and loads the package from source.
 * The aFina consumers are tested against the aFina kernel source from `AFINA_PATH_TEST` or the
 * sibling `aFina/` checkout; without it those tests are skipped (APAYWALL_REQUIRE_AFINA=1 makes
 * that an error instead).
 */

$core = getenv('EVO_CORE_PATH_TEST') ?: dirname(__DIR__, 2) . '/evolution/core';
$core = rtrim(str_replace('\\', '/', $core), '/');

if (!is_file($core . '/vendor/autoload.php')) {
    fwrite(STDERR, "aPaywall tests need an Evolution CMS core to borrow an autoloader from.\n"
        . "Looked in: {$core}\n"
        . "Set EVO_CORE_PATH_TEST to point at one.\n");
    exit(1);
}

define('APAYWALL_EVO_CORE', $core);

$afina = rtrim(str_replace('\\', '/', getenv('AFINA_PATH_TEST') ?: dirname(__DIR__, 2) . '/aFina'), '/');

if (!is_dir($afina . '/src/Delivery')) {
    if (getenv('APAYWALL_REQUIRE_AFINA') === '1') {
        fwrite(STDERR, "aPaywall tests need the aFina kernel source.\nLooked in: {$afina}\nSet AFINA_PATH_TEST to point at it.\n");
        exit(1);
    }

    $afina = '';
}

define('APAYWALL_AFINA_PATH', $afina);

require $core . '/vendor/autoload.php';

$prefixes = ['Elcreator\\aPaywall\\' => dirname(__DIR__) . '/src/'] + ($afina === '' ? [] : ['Elcreator\\aFina\\' => $afina . '/src/']);

foreach ($prefixes as $prefix => $base) {
    spl_autoload_register(static function (string $class) use ($prefix, $base): void {
        if (!str_starts_with($class, $prefix)) {
            return;
        }

        $path = $base . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

        if (is_file($path)) {
            require $path;
        }
    });
}

// composer.json "autoload.files"
require dirname(__DIR__) . '/src/helpers.php';
