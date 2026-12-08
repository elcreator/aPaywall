<?php

/**
 * Test bootstrap: stubs what the CMS would define at boot instead of booting it. The database is
 * in-memory SQLite built by the core's own initial schema and the package's migration.
 */

require __DIR__ . '/autoload.php';

if (!defined('IN_MANAGER_MODE')) {
    define('IN_MANAGER_MODE', false);
    define('IN_INSTALL_MODE', false);
    define('EVO_API_MODE', false);
}

if (!class_exists('DB')) {
    class_alias(\Illuminate\Support\Facades\DB::class, 'DB');
}

/** Stands in for `EvolutionCMS\Core` so `evo()` resolves (`EVO_CLASS` is the documented seam). */
final class PaywallTestCore
{
    public static ?PaywallTestCore $instance = null;

    /** @var array<string, callable> */
    public static array $snippets = [];

    public function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function bound(string $abstract): bool
    {
        return \Illuminate\Container\Container::getInstance()->bound($abstract);
    }

    public function make(string $abstract, array $parameters = [])
    {
        return \Illuminate\Container\Container::getInstance()->make($abstract, $parameters);
    }

    public function addSnippet($name, $code, $namespace = '#', array $defaults = []): void
    {
        self::$snippets[$namespace . $name] = $code;
    }

    public function getConfig($key, $default = null)
    {
        return $default;
    }
}

define('EVO_CLASS', PaywallTestCore::class);

require __DIR__ . '/Support/FakeSite.php';
require __DIR__ . '/helpers.php';
