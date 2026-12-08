<?php

use Elcreator\aPaywall\Cache\CachePolicy;
use Elcreator\aPaywall\Support\Site;
use Elcreator\aPaywall\aPaywallServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;

/** Shared setup for the suite. Helpers are prefixed `pw`. */

/**
 * Level configurations the suite runs against. None uses the example codes of config/aPaywall.php:
 * the package must work with any number of levels and any codes.
 *
 * @return array<string, array{0: list<array<string, mixed>>}>
 */
function pwLevelSets(): array
{
    return [
        'five levels' => [[
            ['code' => 'basic', 'label' => 'Basic', 'rank' => 0],
            ['code' => 'plus', 'label' => 'Plus', 'rank' => 10, 'group' => 'Plus readers'],
            ['code' => 'pro', 'label' => 'Pro', 'rank' => 20, 'group' => 'Pro readers'],
            ['code' => 'team', 'label' => 'Team', 'rank' => 30, 'groups' => ['Team readers', 'Team admins']],
            ['code' => 'enterprise', 'label' => 'Enterprise', 'rank' => 40, 'group' => 'Enterprise readers'],
        ]],
        'two levels' => [[
            ['code' => 'member', 'label' => 'Member', 'rank' => 5, 'group' => 'Members'],
            ['code' => 'open', 'label' => 'Open', 'rank' => -1],
        ]],
    ];
}

final class PwState
{
    public static Container $app;
    public static FakeSite $site;

    /** @var list<string> header lines sent through CachePolicy */
    public static array $headers = [];

    /** @var array<string, int> user group id by name */
    public static array $groups = [];

    public static int $nextUser = 100;

    public static string $downloadRoot = '';
}

/**
 * A fresh container with in-memory SQLite: the core's initial schema, the package's migration,
 * one EVO user group per level group (each with its own document group), the package services.
 *
 * @param list<array<string, mixed>> $levels
 * @param array<string, mixed> $settings merged over config/aPaywall.php
 */
function pwBoot(array $levels, array $settings = []): Container
{
    $app = new PaywallTestContainer();
    Container::setInstance($app);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($app);

    $capsule = new Capsule();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    $events = new Dispatcher($app);
    $capsule->setEventDispatcher($events);
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    Model::setConnectionResolver($capsule->getDatabaseManager());
    Model::setEventDispatcher($events);

    $app->instance('db', $capsule->getDatabaseManager());
    $app->instance('db.schema', $capsule->schema());
    $app->instance('events', $events);

    // The real translator, with the package's namespace as the provider registers it.
    $loader = new FileLoader(new Filesystem(), pwPath('lang'));
    $loader->addNamespace(aPaywallServiceProvider::NAME, pwPath('lang'));
    $app->instance('translator', new Translator($loader, 'en'));

    $defaults = require pwPath('config/aPaywall.php');
    $config = array_replace_recursive($defaults, $settings);
    $config['levels'] = $levels;
    $app->instance('config', new Repository(['cms' => ['settings' => [aPaywallServiceProvider::NAME => $config]]]));

    (require APAYWALL_EVO_CORE . '/database/migrations/2025_12_25_000000_initial_schema.php')->up();
    foreach (glob(pwPath('database/migrations/*.php')) ?: [] as $file) {
        (require $file)->up();
    }

    PaywallTestCore::reset();
    PwState::$app = $app;
    PwState::$site = new FakeSite();
    PwState::$headers = [];
    PwState::$groups = [];
    $app->instance(Site::class, PwState::$site);

    aPaywallServiceProvider::bind($app);
    $app->singleton(CachePolicy::class, static fn () => new CachePolicy(
        static function (string $line): void {
            PwState::$headers[] = $line;
        },
        static fn (): array => [],
        static fn () => PwState::$site->disableConditional(),
        (bool) ($config['cache']['headers'] ?? true),
    ));

    foreach ($levels as $level) {
        $groups = $level['groups'] ?? (isset($level['group']) ? [$level['group']] : []);
        foreach ((array) $groups as $name) {
            pwGroup($name);
        }
    }

    return $app;
}

function pwPath(string $relative = ''): string
{
    return dirname(__DIR__) . ($relative === '' ? '' : '/' . ltrim($relative, '/'));
}

/** An EVO user group with a document group of the same name that it may read (web context). */
function pwGroup(string $name): int
{
    if (isset(PwState::$groups[$name])) {
        return PwState::$groups[$name];
    }

    $id = (int) DB::table('membergroup_names')->insertGetId(['name' => $name]);
    $docGroup = (int) DB::table('documentgroup_names')->insertGetId(['name' => $name . ' docs', 'private_memgroup' => 0, 'private_webgroup' => 1]);
    DB::table('membergroup_access')->insert(['membergroup' => $id, 'documentgroup' => $docGroup, 'context' => 1]);

    return PwState::$groups[$name] = $id;
}

function pwDocGroupOf(string $groupName): int
{
    return (int) DB::table('documentgroup_names')->where('name', $groupName . ' docs')->value('id');
}

/** A web user in the given EVO user groups. */
function pwUser(string ...$groups): int
{
    $id = PwState::$nextUser++;
    DB::table('users')->insert(['id' => $id, 'username' => 'reader' . $id, 'password' => 'x']);
    foreach ($groups as $group) {
        DB::table('member_groups')->insert(['user_group' => pwGroup($group), 'member' => $id]);
    }

    return $id;
}

/** A web user at a level of the given configuration (no group for the lowest). */
function pwUserAt(array $levels, string $code): int
{
    foreach ($levels as $level) {
        if ($level['code'] === $code) {
            $groups = $level['groups'] ?? (isset($level['group']) ? [$level['group']] : []);

            return pwUser(...array_slice((array) $groups, 0, 1));
        }
    }

    throw new InvalidArgumentException('No level ' . $code);
}

/** @return list<string> level codes lowest first */
function pwCodes(array $levels): array
{
    usort($levels, static fn ($a, $b) => $a['rank'] <=> $b['rank']);

    return array_column($levels, 'code');
}

/** A document; `$tv` is its access level TV value (null: no TV on its template). */
function pwDocument(string $title, string $content, ?string $tv = null, bool $private = false, array $docGroups = [], bool $published = true): int
{
    $tvId = (int) DB::table('site_tmplvars')->where('name', 'access_level')->value('id');
    if ($tvId === 0) {
        $tvId = (int) DB::table('site_tmplvars')->insertGetId(['name' => 'access_level', 'type' => 'dropdown', 'default_text' => '']);
        DB::table('site_tmplvar_templates')->insert(['tmplvarid' => $tvId, 'templateid' => 7, 'rank' => 0]);
    }

    $id = (int) DB::table('site_content')->insertGetId([
        'pagetitle' => $title, 'content' => $content, 'introtext' => 'Intro of ' . $title,
        'template' => $tv === null ? 8 : 7, 'published' => $published ? 1 : 0, 'privateweb' => $private ? 1 : 0,
        'alias' => 'doc-' . uniqid(),
    ]);

    if ($tv !== null && $tv !== '') {
        DB::table('site_tmplvar_contentvalues')->insert(['tmplvarid' => $tvId, 'contentid' => $id, 'value' => $tv]);
    }

    foreach ($docGroups as $docGroup) {
        DB::table('document_groups')->insert(['document_group' => $docGroup, 'document' => $id]);
    }

    return $id;
}

/** The document object as the core holds it, with the TV as `[name, value, display, params, type]`. */
function pwDocumentObject(int $id): array
{
    $row = (array) DB::table('site_content')->where('id', $id)->first();
    $value = DB::table('site_tmplvar_contentvalues')->where('contentid', $id)->value('value');
    if ((int) $row['template'] === 7) {
        $row['access_level'] = ['access_level', (string) ($value ?? ''), '', '', 'dropdown'];
    }

    return $row;
}

/** Content whose third paragraph carries a marker that must never leak. */
function pwArticle(): string
{
    return "<p>First paragraph, open to all.</p>\n<p>Second paragraph, still a teaser.</p>\n<p>SECRET-BODY-MARKER the paid part.</p>\n<p>More paid text.</p>";
}

/** The first EVO user group of a level, null for a level without one. */
function pwGroupOf(array $levels, string $code): ?string
{
    foreach ($levels as $level) {
        if ($level['code'] === $code) {
            $groups = (array) ($level['groups'] ?? ($level['group'] ?? []));

            return $groups[0] ?? null;
        }
    }

    return null;
}
