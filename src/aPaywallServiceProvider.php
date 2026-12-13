<?php

namespace Elcreator\aPaywall;

use Composer\InstalledVersions;
use Elcreator\aFina\Review\ReviewSource;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aPaywall\Access\AccessRevision;
use Elcreator\aPaywall\Access\GroupHolders;
use Elcreator\aPaywall\Access\MembershipRepository;
use Elcreator\aPaywall\Access\RequiredLevels;
use Elcreator\aPaywall\Access\SessionRefresher;
use Elcreator\aPaywall\Ads\AdSlots;
use Elcreator\aPaywall\Cache\CachePolicy;
use Elcreator\aPaywall\Console\BumpCommand;
use Elcreator\aPaywall\Console\CheckCommand;
use Elcreator\aPaywall\Console\LevelCommand;
use Elcreator\aPaywall\Console\TvCommand;
use Elcreator\aPaywall\Content\ContentGate;
use Elcreator\aPaywall\Content\PastDueBanner;
use Elcreator\aPaywall\Content\RefusedPage;
use Elcreator\aPaywall\Content\Upsell;
use Elcreator\aPaywall\Credits\Credits;
use Elcreator\aPaywall\Downloads\DiskFileStore;
use Elcreator\aPaywall\Downloads\DownloadKey;
use Elcreator\aPaywall\Downloads\Downloads;
use Elcreator\aPaywall\Downloads\DownloadsBlock;
use Elcreator\aPaywall\Downloads\FileStore;
use Elcreator\aPaywall\Downloads\LinkSigner;
use Elcreator\aPaywall\Downloads\LocalFileStore;
use Elcreator\aPaywall\Http\CreditController;
use Elcreator\aPaywall\Http\DownloadController;
use Elcreator\aPaywall\Integration\Afina\AllowanceSubscriber;
use Elcreator\aPaywall\Integration\Afina\EntitlementSubscriber;
use Elcreator\aPaywall\Integration\Afina\MembershipSubscriber;
use Elcreator\aPaywall\Integration\Afina\OrderLoader;
use Elcreator\aPaywall\Levels\InvalidLevelConfig;
use Elcreator\aPaywall\Levels\Levels;
use Elcreator\aPaywall\Privacy\ErasureReviews;
use Elcreator\aPaywall\Privacy\SubjectData;
use Elcreator\aPaywall\Privacy\SubjectListener;
use Elcreator\aPaywall\Purchases\Catalog;
use Elcreator\aPaywall\Purchases\CourseGroups;
use Elcreator\aPaywall\Purchases\CourseMembership;
use Elcreator\aPaywall\Support\Locks;
use Elcreator\aPaywall\Purchases\Entitlements;
use Elcreator\aPaywall\Purchases\InvalidProductConfig;
use Elcreator\aPaywall\Purchases\OrderPolicy;
use Elcreator\aPaywall\Purchases\PurchaseOrders;
use Elcreator\aPaywall\Purchases\PurchaseReconciler;
use Elcreator\aPaywall\Purchases\Rights;
use Elcreator\aPaywall\Purchases\ShopOrderEvents;
use Elcreator\aPaywall\Subscriptions\LevelGrants;
use Elcreator\aPaywall\Subscriptions\LevelMap;
use Elcreator\aPaywall\Subscriptions\MembershipContract;
use Elcreator\aPaywall\Support\EvoSite;
use Elcreator\aPaywall\Support\Site;
use Elcreator\aPaywall\Support\TvSync;
use Elcreator\aPaywall\Withdrawal\CheckoutGuard;
use Elcreator\aPaywall\Withdrawal\Consents;
use Elcreator\aPaywall\Withdrawal\ShopLines;
use Elcreator\aPaywall\Withdrawal\WaiverField;
use Elcreator\aPaywall\Withdrawal\WithdrawalSettings;
use EvolutionCMS\ServiceProvider;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Access levels on EVO user groups, the session refresh, teaser, upsell, house ads and cache
 * safety. Snippets (all meant to be called uncached, `[!...!]`):
 *
 * - `aPaywallContent`  the document text or a teaser and the upsell block;
 * - `aPaywallUpsell`   the upsell block of the `unauthorized_page`;
 * - `aPaywallAds`      a house ad below `hide_from`, nothing from it on;
 * - `aPaywallLock`     a lock mark for a document in a listing (`&id`);
 * - `aPaywallLevel`    the reader's level code, or its label with `&field=`label``;
 * - `aPaywallDownloads` the reader's downloads (`&order`, `&credit=1`);
 * - `aPaywallWithdrawal` the right of withdrawal waiver checkbox for the checkout form;
 * - `aPaywallPastDue`  a notice for a member whose renewal failed, kept by the grace window.
 *
 * One-off products: an aFina consumer per environment grants them for paid orders (when aFina is
 * installed), sCommerce checkout hooks ask for the waiver, and two routes serve downloads and
 * credit spends.
 */
class aPaywallServiceProvider extends ServiceProvider
{
    /**
     * Manager icon: a Tabler name for 3.6 (check the installed blade-tabler-icons has it: `svg()` throws on one it
     * lacks) and Font Awesome 5 for 3.5. No menu entry uses it yet.
     */
    public const MODULE_ICON = 'tabler-lock-dollar';
    public const MODULE_ICON_FALLBACK = 'fa fa-user-lock';

    /** Translation namespace, and the config key under `cms.settings`. */
    public const NAME = 'aPaywall';
    public const PACKAGE = 'elcreator/apaywall';

    /** The installed version as composer reports it (tag or `dev-<branch>`); `dev` when not installed by composer. */
    public static function version(): string
    {
        try {
            return class_exists(InstalledVersions::class) && InstalledVersions::isInstalled(self::PACKAGE)
                ? (string) InstalledVersions::getPrettyVersion(self::PACKAGE) : 'dev';
        } catch (\Throwable) {
            return 'dev';
        }
    }

    /** Snippets that stay when the package is off: the access gate and the downloads of what was paid; the rest sells or manages. */
    public const GATE_SNIPPETS = ['aPaywallContent', 'aPaywallUpsell', 'aPaywallLock', 'aPaywallLevel', 'aPaywallDownloads'];

    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__) . '/config/aPaywall.php', 'cms.settings.' . self::NAME);

        self::bind($this->app);

        if (self::enabled($this->app)) {
            $this->commands([CheckCommand::class, TvCommand::class, BumpCommand::class, LevelCommand::class]);
        }

        // Also when off: a payment that arrives as an event still grants its access.
        self::subscribe($this->app);

        // Also when off: what the package stores stays subject to export and erasure.
        if ($this->app->bound('events')) {
            $this->app['events']->listen(SubjectListener::EVENT, new SubjectListener(fn (): SubjectData => $this->app->make(SubjectData::class)));
        }

        // As callAfterResolving(): also when aFina resolved its sources before this provider registered.
        if (interface_exists(ReviewSource::class)) {
            $this->callAfterResolving(ReviewSources::class, static fn (ReviewSources $sources, $app) => $sources->get(ErasureReviews::KEY) === null
                && $sources->add(new ErasureReviews($app->make('db')->connection())));
        }
    }

    /** The top-level `enabled` switch (APAYWALL_ENABLED). */
    public static function enabled(Container $app): bool
    {
        return (bool) $app['config']->get('cms.settings.' . self::NAME . '.enabled', true);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);

        // Off, the access gate, the credit route, the downloads snippet and the checkout refusal stay: they serve what was paid.
        Listeners::register($this->app['events'], $this->app);
        self::listenToShop($this->app['events'], $this->app, self::enabled($this->app));
        $this->registerSnippets();

        if ($this->app->bound('router')) {
            $this->loadRoutesFrom(dirname(__DIR__) . '/routes/web.php');
        }

        self::registerMcpTools($this->app);
    }

    /**
     * Offers the read-only `paywall.*` tools to AI agents when eMCP (evolution-cms/emcp) is installed,
     * on aFina's shared admin and MCP layer (manager identity, permissions, error results). Without
     * either nothing under Mcp is loaded.
     */
    public static function registerMcpTools(Container $app): bool
    {
        $registry = 'EvolutionCMS\eMCP\Services\ToolRegistry';

        if (!self::enabled($app) || !(bool) $app['config']->get('cms.settings.' . self::NAME . '.mcp.enabled', true)
            || !interface_exists('EvolutionCMS\eMCP\Contracts\ToolProvider') || !class_exists($registry)
            // Compat, not AfinaTool: loading AfinaTool needs eMCP contracts that Compat::ensure() may still have to alias.
            || !class_exists('Elcreator\aFina\Mcp\Compat')) {
            return false;
        }

        \Elcreator\aFina\Mcp\Compat::ensure();
        $app->make($registry)->register(new Mcp\ToolProvider());

        return true;
    }

    /**
     * aFina consumers for the configured environments, once aFina's registry exists: before the
     * delivery worker reads the minimisation policy, never while the provider registers. Without
     * aFina nothing is subscribed.
     */
    public static function subscribe(Container $app): void
    {
        if (!interface_exists('Elcreator\aFina\Delivery\EventSubscriberInterface')) {
            return;
        }

        $registry = 'Elcreator\aFina\Events\SubscriptionRegistry';
        $subscribe = static function ($registry, Container $app): void {
            $settings = (array) $app['config']->get('cms.settings.' . self::NAME, []);
            $policy = $app->make(OrderPolicy::class);

            foreach ($policy->environments as $environment) {
                (new EntitlementSubscriber($environment, $policy, new OrderLoader($app), static fn () => $app->make(PurchaseReconciler::class)))
                    ->register($registry, $app['config']);
                (new AllowanceSubscriber($environment, (string) ($settings['credits']['allowance'] ?? 'downloads'), static fn () => $app->make(Credits::class)))
                    ->register($registry, $app['config']);
                (new MembershipSubscriber($environment, static fn () => $app->make(LevelGrants::class), static fn () => $app->make(LevelMap::class),
                    trim((string) ($settings['subscriptions']['source'] ?? '')) ?: MembershipContract::SOURCE))
                    ->register($registry, $app['config']);
            }
        };

        if ($app->resolved($registry)) {
            $subscribe($app->make($registry), $app);
        } else {
            $app->afterResolving($registry, $subscribe);
        }
    }

    /**
     * sCommerce checkout and order hooks, by event name: sCommerce classes are never loaded. Off
     * (`$checkout` false), the waiver rules and the consent copy go, but the refusal of an order
     * with a paywall product stays, and so do the order endings: a cancelled order must still take
     * its access back.
     */
    public static function listenToShop(Dispatcher $events, Container $app, bool $checkout = true): void
    {
        self::listenToCheckout($events, $app, $checkout);

        // Also without aFina, and for a force-deleted order, whose row aFina can no longer read.
        foreach (['sCommerce.OrderCancelled' => 'cancelled', 'sCommerce.OrderDeleted' => 'deleted'] as $event => $reason) {
            $events->listen($event, static function ($payload) use ($app, $reason): void {
                if (is_array($payload)) {
                    $app->make(ShopOrderEvents::class)->ended($payload, $reason);
                }
            });
        }
    }

    private static function listenToCheckout(Dispatcher $events, Container $app, bool $selling): void
    {
        if ($selling) {
            $events->listen('sCommerce.CheckoutValidationRules', static function ($payload) use ($app): void {
                if (is_array($payload)) {
                    $app->make(CheckoutGuard::class)->rules($payload);
                }
            });
        }

        // Refusals propagate on purpose: sCommerce answers them with the message and saves nothing.
        $events->listen('sCommerce.BeforeOrderCreate', static function ($payload) use ($app): void {
            if (is_array($payload)) {
                $app->make(CheckoutGuard::class)->beforeCreate($payload);
            }
        });

        if ($selling) {
            $events->listen('sCommerce.OrderCreated', static function ($payload) use ($app): void {
                if (is_array($payload)) {
                    $app->make(CheckoutGuard::class)->created($payload);
                }
            });
        }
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

        self::bindPurchases($app, $settings, $db);
    }

    /**
     * @param \Closure(): array<string, mixed> $settings
     * @param \Closure(Container): \Illuminate\Database\ConnectionInterface $db
     */
    private static function bindPurchases(Container $app, \Closure $settings, \Closure $db): void
    {
        $catalog = static fn () => $app->make(Catalog::class);

        $app->singleton(Catalog::class, static fn ($app) => Catalog::fromConfig($settings()['products'] ?? null, $app->make(Levels::class)));
        $app->singleton(OrderPolicy::class, static fn () => OrderPolicy::fromConfig((array) ($settings()['orders'] ?? [])));
        $app->singleton(Entitlements::class, static fn ($app) => new Entitlements($db($app), $app->make(OrderPolicy::class)->environments));
        $app->singleton(PurchaseOrders::class, static fn ($app) => new PurchaseOrders($db($app)));
        $app->singleton(CourseGroups::class, static fn ($app) => new CourseGroups($db($app)));
        $app->singleton(Locks::class, static fn ($app) => new Locks($db($app)));
        $app->singleton(CourseMembership::class, static fn ($app) => new CourseMembership(
            $app->make(CourseGroups::class),
            $app->make(Entitlements::class),
            $app->make(Locks::class),
            $app->make(GroupHolders::class),
        ));
        $app->singleton(GroupHolders::class, static fn ($app) => new GroupHolders(
            $db($app),
            $app->make(CourseGroups::class),
            $app->make(Entitlements::class),
            static fn () => $app->make(Levels::class),
        ));
        $app->singleton(LevelMap::class, static fn ($app) => LevelMap::fromConfig((array) ($settings()['subscriptions'] ?? []), $app->make(Levels::class)));
        $app->singleton(LevelGrants::class, static fn ($app) => new LevelGrants(
            $db($app),
            static fn () => $app->make(Levels::class),
            $app->make(CourseGroups::class),
            $app->make(CourseMembership::class),
            $app->make(Locks::class),
            $app->make(AccessRevision::class),
            $app->make(GroupHolders::class),
        ));
        $app->singleton(PastDueBanner::class, static fn ($app) => new PastDueBanner(
            $app->make(LevelGrants::class),
            $app->make(Levels::class),
            $app->make(Site::class),
            $app->make(CachePolicy::class),
            trim((string) ($settings()['subscriptions']['billing_page'] ?? '')),
        ));
        $app->singleton(PurchaseReconciler::class, static fn ($app) => new PurchaseReconciler(
            $db($app),
            $catalog,
            $app->make(OrderPolicy::class),
            $app->make(Entitlements::class),
            $app->make(PurchaseOrders::class),
            $app->make(CourseMembership::class),
            $app->make(AccessRevision::class),
            $app->make(Locks::class),
        ));
        $app->singleton(Rights::class, static fn ($app) => new Rights(
            $app->make(Entitlements::class),
            static fn (string $level, int $userId): bool => $app->make(Paywall::class)->allows($level, $userId),
        ));
        $app->singleton(Credits::class, static fn ($app) => new Credits(
            $db($app),
            $catalog,
            $app->make(Entitlements::class),
            $app->make(Rights::class),
            $app->make(CourseMembership::class),
            $app->make(Locks::class),
            $app->make(AccessRevision::class),
        ));
        $app->singleton(DownloadKey::class, static fn ($app) => new DownloadKey($db($app), (string) ($settings()['downloads']['key'] ?? '')));
        $app->singleton(LinkSigner::class, static fn ($app) => new LinkSigner($app->make(DownloadKey::class)));

        if (!$app->bound(FileStore::class)) {
            $app->singleton(FileStore::class, static function ($app) use ($settings): FileStore {
                $downloads = (array) ($settings()['downloads'] ?? []);
                $disk = trim((string) ($downloads['disk'] ?? ''));

                if ($disk !== '') {
                    return new DiskFileStore(static fn () => $app->make('filesystem')->disk($disk));
                }

                $root = trim((string) ($downloads['root'] ?? ''));

                return new LocalFileStore($root !== '' ? $root : (defined('EVO_STORAGE_PATH') ? EVO_STORAGE_PATH : dirname(__DIR__, 4) . '/storage/') . 'app/paywall');
            });
        }

        $app->singleton(Downloads::class, static fn ($app) => new Downloads(
            $catalog,
            $app->make(Rights::class),
            $app->make(Entitlements::class),
            $app->make(LinkSigner::class),
            (int) ($settings()['downloads']['link_minutes'] ?? 30),
            static fn (string $token): string => $app->make(Site::class)->routeUrl('paywall/download/' . $token),
        ));
        $app->singleton(DownloadsBlock::class, static fn ($app) => new DownloadsBlock(
            $app->make(Downloads::class),
            $app->make(Credits::class),
            $catalog,
            $app->make(Rights::class),
            $app->make(Site::class),
            $app->make(CachePolicy::class),
            $app->make(OrderPolicy::class)->source,
        ));
        $app->bind(DownloadController::class, static fn ($app) => new DownloadController(
            $app->make(Downloads::class),
            static fn () => $app->make(FileStore::class),
            $app->make(SessionRefresher::class),
            $app->make(Site::class),
        ));
        $app->bind(CreditController::class, static fn ($app) => new CreditController(
            $app->make(Credits::class),
            $app->make(SessionRefresher::class),
            $app->make(Site::class),
        ));
        $app->singleton(WithdrawalSettings::class, static fn () => WithdrawalSettings::fromConfig((array) ($settings()['withdrawal'] ?? [])));
        $app->singleton(Consents::class, static fn ($app) => new Consents($db($app), $app->make(Locks::class)));
        $app->singleton(SubjectData::class, static fn ($app) => new SubjectData(
            $db($app),
            $app->make(PurchaseReconciler::class),
            $app->make(PurchaseOrders::class),
            $app->make(CourseMembership::class),
        ));
        $app->singleton(CheckoutGuard::class, static fn ($app) => new CheckoutGuard(
            $catalog,
            $app->make(WithdrawalSettings::class),
            $app->make(Consents::class),
            $app->make(Site::class),
            true,
            $app->make(ShopLines::class),
            (bool) ($settings()['enabled'] ?? true),
        ));
        $app->singleton(ShopLines::class, static fn ($app) => new ShopLines($app));
        $app->singleton(WaiverField::class, static fn ($app) => new WaiverField(
            $app->make(WithdrawalSettings::class),
            $app->make(CheckoutGuard::class),
            $app->make(Site::class),
            $app->make(CachePolicy::class),
            $app->make(ShopLines::class),
            static fn (): array => $_POST + $_GET,
        ));
        $app->singleton(ShopOrderEvents::class, static fn ($app) => new ShopOrderEvents(
            static fn () => $app->make(PurchaseReconciler::class),
            $app->make(Site::class),
        ));
    }

    /**
     * The snippet bodies, by name. Each takes the snippet parameters; a broken configuration or any
     * other failure gives an empty string (never the full text) and a warning in the event log.
     *
     * @return array<string, \Closure(array<string, mixed>): string>
     */
    public static function snippets(Container $app): array
    {
        $guard = static function (\Closure $render) use ($app): \Closure {
            return static function ($params = []) use ($render, $app): string {
                try {
                    return $render(is_array($params) ? $params : []);
                } catch (InvalidLevelConfig|InvalidProductConfig $e) {
                    $app->make(Site::class)->logWarning($e->getMessage());

                    return '';
                } catch (\Throwable $e) {
                    // E.g. before `artisan migrate` or with a malformed download key: nothing rather than a broken page.
                    $app->make(Site::class)->logWarning('aPaywall: ' . $e->getMessage());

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
            'aPaywallDownloads' => $guard(static fn (array $p): string => $app->make(DownloadsBlock::class)->render($p)),
            'aPaywallWithdrawal' => $guard(static fn (array $p): string => $app->make(WaiverField::class)->render($p)),
            'aPaywallPastDue' => $guard(static fn (array $p): string => $app->make(PastDueBanner::class)->render()),
        ];
    }

    protected function registerSnippets(): void
    {
        $enabled = self::enabled($this->app);

        foreach (self::snippets($this->app) as $name => $body) {
            if (!$enabled && !in_array($name, self::GATE_SNIPPETS, true)) {
                continue;
            }

            evo()->addSnippet($name, $body, '');
        }
    }
}
