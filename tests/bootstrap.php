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

    /** The manager eMCP runs a tool call as, and that manager's permissions. */
    public static int $manager = 0;

    /** @var list<string> */
    public static array $permissions = [];

    /** @var array<string, string> */
    public static array $chunks = [];

    /** @var list<array{int, int, string, string}> */
    public static array $events = [];

    public array $documentObject = [];

    public $documentGenerated = null;

    public $documentOutput = null;

    public bool $useConditional = true;

    public string $documentContent = '';

    /** Like Core::prepareResponse(): the first parse; its result is what the page cache keeps. */
    public function prepareResponse(string $template): void
    {
        $this->documentContent = $this->parseDocumentSource($template);
    }

    /** Like Core::outputContent(): `[!...!]` become tags and are parsed, for the response only. */
    public function outputContent(): void
    {
        $this->documentOutput = str_replace(['[!', '!]'], ['[[', ']]'], $this->documentContent);
        $this->documentOutput = $this->parseDocumentSource($this->documentOutput);
    }

    public function parseDocumentSource(string $source): string
    {
        // As the core does each pass, for OnParseDocument: documentOutput is set in the first parse too.
        $this->documentOutput = $source;

        return (string) preg_replace_callback('/\[\[(\w+)\]\]/', static function (array $m): string {
            $snippet = self::$snippets[$m[1]] ?? null;

            return $snippet === null ? '' : (string) $snippet([]);
        }, $source);
    }

    public static function reset(): void
    {
        // evo() keeps the first instance in a global, so the instance stays and its state is reset.
        $core = self::$instance ??= new self();
        $core->documentObject = [];
        $core->documentGenerated = null;
        $core->documentOutput = null;
        $core->useConditional = true;
        $core->documentContent = '';
        self::$config = [];
        self::$webUser = 0;
        self::$manager = 0;
        self::$permissions = [];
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
        if ($context === 'mgr') {
            return self::$manager > 0 ? self::$manager : false;
        }

        return $context === 'web' && self::$webUser > 0 ? self::$webUser : false;
    }

    public function hasPermission($permission, $context = '')
    {
        return $context === 'mgr' && self::$manager > 0 && in_array($permission, self::$permissions, true);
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
require __DIR__ . '/Support/NoSeekStream.php';
require __DIR__ . '/helpers.php';
require __DIR__ . '/purchases.php';
