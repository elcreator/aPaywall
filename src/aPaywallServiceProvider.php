<?php

namespace Elcreator\aPaywall;

use Elcreator\aPaywall\Access\AccessRevision;
use Elcreator\aPaywall\Access\MembershipRepository;
use Elcreator\aPaywall\Access\RequiredLevels;
use Elcreator\aPaywall\Access\SessionRefresher;
use Elcreator\aPaywall\Ads\AdSlots;
use Elcreator\aPaywall\Cache\CachePolicy;
use Elcreator\aPaywall\Console\BumpCommand;
use Elcreator\aPaywall\Console\CheckCommand;
use Elcreator\aPaywall\Console\TvCommand;
use Elcreator\aPaywall\Content\ContentGate;
use Elcreator\aPaywall\Content\RefusedPage;
use Elcreator\aPaywall\Content\Upsell;
use Elcreator\aPaywall\Levels\InvalidLevelConfig;
use Elcreator\aPaywall\Levels\Levels;
use Elcreator\aPaywall\Support\EvoSite;
use Elcreator\aPaywall\Support\Site;
use Elcreator\aPaywall\Support\TvSync;
use EvolutionCMS\ServiceProvider;
use Illuminate\Contracts\Container\Container;

/**
 * Access levels on EVO user groups, the session refresh, teaser, upsell, house ads and cache
 * safety. Snippets (all meant to be called uncached, `[!...!]`):
 *
 * - `aPaywallContent`  the document text or a teaser and the upsell block;
 * - `aPaywallUpsell`   the upsell block of the `unauthorized_page`;
 * - `aPaywallAds`      a house ad below `hide_from`, nothing from it on;
 * - `aPaywallLock`     a lock mark for a document in a listing (`&id`);
 * - `aPaywallLevel`    the reader's level code, or its label with `&field=`label``.
 */
class aPaywallServiceProvider extends ServiceProvider
{
    /** Translation namespace, and the config key under `cms.settings`. */
    public const NAME = 'aPaywall';
    public const VERSION = '0.1.0';

    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__) . '/config/aPaywall.php', 'cms.settings.' . self::NAME);

        self::bind($this->app);

        $this->commands([CheckCommand::class, TvCommand::class, BumpCommand::class]);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);

        Listeners::register($this->app['events'], $this->app);
        $this->registerSnippets();
    }

    /** The services; also used by the tests with their own Site. */
    public static function bind(Container $app): void
    {
        $settings = static fn (): array => (array) config('cms.settings.' . self::NAME, []);
        $db = static fn ($app) => $app->make('db')->connection();

        if (!$app->bound(Site::class)) {
            $app->singleton(Site::class, EvoSite::class);
        }

        $app->singleton(Levels::class, static fn () => Levels::fromConfig($settings()['levels'] ?? null));
        $app->singleton(MembershipRepository::class, static fn ($app) => new MembershipRepository($db($app)));
        $app->singleton(AccessRevision::class, static fn ($app) => new AccessRevision($db($app)));
        $app->singleton(SessionRefresher::class, static fn ($app) => new SessionRefresher(
            $app->make(AccessRevision::class),
            $app->make(MembershipRepository::class),
        ));
        $app->singleton(RequiredLevels::class, static fn ($app) => new RequiredLevels(
            $db($app),
            $app->make(Levels::class),
            (string) ($settings()['tv'] ?? 'access_level'),
        ));
        $app->singleton(CachePolicy::class, static fn ($app) => new CachePolicy(
            static function (string $line): void {
                if (!headers_sent()) {
                    header($line);
                }
            },
            static fn (): array => headers_list(),
            static fn () => $app->make(Site::class)->disableConditional(),
            (bool) ($settings()['cache']['headers'] ?? true),
        ));
        $app->singleton(Paywall::class, static fn ($app) => new Paywall(
            $app->make(Levels::class),
            $app->make(MembershipRepository::class),
            $app->make(RequiredLevels::class),
            $app->make(Site::class),
            $app->make(CachePolicy::class),
        ));
        $app->singleton(Upsell::class, static fn ($app) => new Upsell($app->make(Site::class), $settings()));
        $app->singleton(ContentGate::class, static fn ($app) => new ContentGate(
            $app->make(Paywall::class),
            $app->make(RequiredLevels::class),
            $app->make(Upsell::class),
            $app->make(Site::class),
            $settings(),
            (bool) ($settings()['cache']['page_key'] ?? true) && (int) $app->make(Site::class)->config('cache_type', 1) === 2,
        ));
        $app->singleton(RefusedPage::class, static fn ($app) => new RefusedPage(
            $app->make(Paywall::class),
            $app->make(RequiredLevels::class),
            $app->make(Upsell::class),
            $app->make(Site::class),
        ));
        $app->singleton(AdSlots::class, static fn ($app) => new AdSlots(
            $app->make(Paywall::class),
            $app->make(Site::class),
            (array) ($settings()['ads'] ?? []),
            (string) ($settings()['pages']['pricing'] ?? ''),
        ));
        $app->singleton(TvSync::class, static fn ($app) => new TvSync($db($app)));
    }

    /**
     * The snippet bodies, by name. Each takes the snippet parameters; a broken level configuration
     * gives an empty string (never the full text) and a warning in the event log.
     *
     * @return array<string, \Closure(array<string, mixed>): string>
     */
    public static function snippets(Container $app): array
    {
        $guard = static function (\Closure $render) use ($app): \Closure {
            return static function ($params = []) use ($render, $app): string {
                try {
                    return $render(is_array($params) ? $params : []);
                } catch (InvalidLevelConfig $e) {
                    $app->make(Site::class)->logWarning($e->getMessage());

                    return '';
                }
            };
        };

        return [
            'aPaywallContent' => $guard(static fn (array $p): string => $app->make(ContentGate::class)->render($p)),
            'aPaywallUpsell' => $guard(static fn (array $p): string => $app->make(RefusedPage::class)->render($p['refurl'] ?? ($_REQUEST['refurl'] ?? null))),
            'aPaywallAds' => $guard(static fn (array $p): string => $app->make(AdSlots::class)->render(
                (string) ($p['slot'] ?? ''),
                isset($p['hide_from']) ? (string) $p['hide_from'] : null,
            )),
            'aPaywallLock' => $guard(static fn (array $p): string => $app->make(Paywall::class)->lockIcon((int) ($p['id'] ?? 0))),
            'aPaywallLevel' => $guard(static function (array $p) use ($app): string {
                $level = $app->make(Paywall::class)->levelOf();

                return htmlspecialchars(($p['field'] ?? 'code') === 'label' ? $level->label : $level->code, ENT_QUOTES, 'UTF-8');
            }),
        ];
    }

    protected function registerSnippets(): void
    {
        foreach (self::snippets($this->app) as $name => $body) {
            evo()->addSnippet($name, $body, '');
        }
    }
}
