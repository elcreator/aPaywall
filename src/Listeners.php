<?php

namespace Elcreator\aPaywall;

use Elcreator\aPaywall\Access\AccessRevision;
use Elcreator\aPaywall\Access\SessionRefresher;
use Elcreator\aPaywall\Cache\CachePolicy;
use Elcreator\aPaywall\Levels\InvalidLevelConfig;
use Elcreator\aPaywall\Support\Site;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * The package's event listeners. Laravel listeners run before the database plugins of the same
 * event in Core::invokeEvent(), so the session is current before any plugin looks at it.
 */
final class Listeners
{
    public const MEMBER_GROUP = 'EvolutionCMS\\Models\\MemberGroup';
    public const GROUP_ACCESS = 'EvolutionCMS\\Models\\MembergroupAccess';

    public function __construct(private readonly Container $app)
    {
    }

    public static function register(Dispatcher $events, Container $app): void
    {
        $listeners = new self($app);

        $events->listen('evolution.OnWebPageInit', [$listeners, 'onWebPageInit']);
        $events->listen('evolution.OnMakePageCacheKey', [$listeners, 'onMakePageCacheKey']);
        $events->listen('evolution.OnWebPagePrerender', [$listeners, 'onWebPagePrerender']);
        $events->listen('evolution.OnUserFormSave', [$listeners, 'onUserFormSave']);

        // UserManager::setGroups() deletes and re-creates the rows without an event of its own.
        $events->listen('eloquent.created: ' . self::MEMBER_GROUP, [$listeners, 'onMemberGroupChanged']);
        $events->listen('eloquent.deleted: ' . self::MEMBER_GROUP, [$listeners, 'onMemberGroupChanged']);
        $events->listen('eloquent.saved: ' . self::GROUP_ACCESS, [$listeners, 'onGroupAccessChanged']);
        $events->listen('eloquent.deleted: ' . self::GROUP_ACCESS, [$listeners, 'onGroupAccessChanged']);
    }

    /** Before both access checks of the core (cached page and database load). */
    public function onWebPageInit(): void
    {
        if (!isset($_SESSION) || !is_array($_SESSION)) {
            return;
        }

        $this->guard(fn () => $this->app->make(SessionRefresher::class)->refresh($_SESSION));
    }

    /**
     * With cache_type = 2, the page cache key gets the reader's level. The core passes `hash` by
     * reference, so the key is changed in place: a later listener builds on it, and a return value
     * (which the core would prefer) is not needed.
     *
     * @param array<string, mixed> $params
     */
    public function onMakePageCacheKey($params = []): void
    {
        if (!is_array($params) || !array_key_exists('hash', $params) || !$this->setting('cache.page_key', true)) {
            return;
        }

        if ((int) $this->app->make(Site::class)->config('cache_type', 1) !== 2) {
            return;
        }

        $this->guard(function () use (&$params) {
            $paywall = $this->app->make(Paywall::class);
            $signedIn = !$paywall->isGuest();
            $params['hash'] = CachePolicy::pageCacheKey(
                (string) $params['hash'],
                $paywall->level(),
                $signedIn,
                $signedIn ? $paywall->documentGroupsOf() : [],
            );
        });
    }

    public function onWebPagePrerender(): void
    {
        $this->guard(fn () => $this->app->make(CachePolicy::class)->apply());
    }

    /** @param array<string, mixed> $params */
    public function onUserFormSave($params = []): void
    {
        $id = is_array($params) ? (int) ($params['userid'] ?? $params['id'] ?? 0) : 0;

        if ($id > 0) {
            $this->guard(fn () => $this->app->make(AccessRevision::class)->bump($id));
        }
    }

    public function onMemberGroupChanged($model = null): void
    {
        $member = is_object($model) ? (int) ($model->member ?? 0) : 0;

        if ($member > 0) {
            $this->guard(fn () => $this->app->make(AccessRevision::class)->bump($member));
        }
    }

    public function onGroupAccessChanged(): void
    {
        $this->guard(fn () => $this->app->make(AccessRevision::class)->bumpAll());
    }

    private function setting(string $key, mixed $default): mixed
    {
        return config('cms.settings.' . aPaywallServiceProvider::NAME . '.' . $key, $default);
    }

    /**
     * A broken level configuration or a missing table (before `artisan migrate`) must not break a
     * page or a user save: the step is logged and skipped.
     */
    private function guard(\Closure $step): void
    {
        try {
            $step();
        } catch (\Throwable $e) {
            $message = $e instanceof InvalidLevelConfig ? $e->getMessage() : 'aPaywall: ' . $e->getMessage();

            try {
                $this->app->make(Site::class)->logWarning($message);
            } catch (\Throwable) {
                // Nothing left to report to.
            }
        }
    }
}
