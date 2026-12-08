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

    /** @var array<string, mixed> */
    public static array $config = [];

    public static int $webUser = 0;

    /** @var array<string, string> */
    public static array $chunks = [];

    /** @var list<array{int, int, string, string}> */
    public static array $events = [];

    public array $documentObject = [];

    public $documentGenerated = null;

    public $documentOutput = null;

    public bool $useConditional = true;

    public static function reset(): void
    {
        // evo() keeps the first instance in a global, so the instance stays and its state is reset.
        $core = self::$instance ??= new self();
        $core->documentObject = [];
        $core->documentGenerated = null;
        $core->documentOutput = null;
        $core->useConditional = true;
        self::$config = [];
        self::$webUser = 0;
        self::$chunks = [];
        self::$events = [];
        self::$snippets = [];
    }

    public function getConfig($key, $default = null)
    {
        return self::$config[$key] ?? $default;
    }

    public function getLoginUserID($context = '')
    {
        return $context === 'web' && self::$webUser > 0 ? self::$webUser : false;
    }

    public function getChunk($name)
    {
        return self::$chunks[$name] ?? null;
    }

    public function parseText($tpl = '', $ph = [], $left = '[+', $right = '+]', $execModifier = true)
    {
        foreach ($ph as $key => $value) {
            $tpl = str_replace($left . $key . $right, (string) $value, $tpl);
        }

        return $tpl;
    }

    public function makeUrl($id, $alias = '', $args = '', $scheme = '')
    {
        return '/page-' . (int) $id . '.html' . ($args === '' ? '' : '?' . $args);
    }

    public function logEvent($evtid, $type, $msg, $source = 'Parser')
    {
        self::$events[] = [(int) $evtid, (int) $type, (string) $msg, (string) $source];
    }
}

define('EVO_CLASS', PaywallTestCore::class);

/** The test container; console commands ask the application whether tests are running. */
final class PaywallTestContainer extends \Illuminate\Container\Container
{
    public function runningUnitTests(): bool
    {
        return true;
    }
}

require __DIR__ . '/Support/FakeSite.php';
require __DIR__ . '/helpers.php';
