<?php

use Elcreator\aPaywall\Access\AccessRevision;
use Elcreator\aPaywall\Console\CheckCommand;
use Elcreator\aPaywall\Content\RefusedPage;
use Elcreator\aPaywall\Listeners;
use Elcreator\aPaywall\Paywall;
use Elcreator\aPaywall\Support\EvoSite;
use Elcreator\aPaywall\Support\Site;
use Elcreator\aPaywall\aPaywallServiceProvider;
use EvolutionCMS\Models\MemberGroup;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

it('reads the request from the core', function () {
    pwBoot(pwLevelSets()['two levels'][0]);
    $site = new EvoSite();
    $core = evo();

    PaywallTestCore::$webUser = 42;
    PaywallTestCore::$config = ['cache_type' => 2];
    PaywallTestCore::$chunks = ['ad' => '<b>[+slot+]</b>'];
    $core->documentObject = ['id' => 5, 'content' => 'Body'];

    expect($site->userId())->toBe(42)
        ->and($site->document())->toBe(['id' => 5, 'content' => 'Body'])
        ->and($site->config('cache_type'))->toBe(2)
        ->and($site->chunk('ad'))->toBe('<b>[+slot+]</b>')
        ->and($site->chunk('missing'))->toBeNull()
        ->and($site->chunk(''))->toBeNull()
        ->and($site->parse('<b>[+slot+]</b>', ['slot' => 'top']))->toBe('<b>top</b>')
        ->and($site->url(7, ['refurl' => '/a b/']))->toBe('/page-7.html?refurl=%2Fa+b%2F')
        ->and($site->url('7'))->toBe('/page-7.html')
        ->and($site->url(0))->toBe('')
        ->and($site->url('/plans/', ['x' => 1]))->toBe('/plans/?x=1')
        ->and($site->url('/plans/?a=1', ['x' => 1]))->toBe('/plans/?a=1&x=1')
        ->and($site->url('https://example.com/'))->toBe('')
        ->and($site->url('//example.com/'))->toBe('')
        ->and($site->url('javascript:alert(1)'))->toBe('');

    $site->disableConditional();
    $site->logWarning('Bad <level>');
    expect($core->useConditional)->toBeFalse()
        ->and(PaywallTestCore::$events)->toBe([[0, 2, 'Bad &lt;level&gt;', 'aPaywall']]);

    PaywallTestCore::$webUser = 0;
    expect($site->userId())->toBe(0);
});

it('treats every call on a cacheable page as cached unless it runs inside outputContent()', function () {
    pwBoot(pwLevelSets()['two levels'][0]);
    $site = new EvoSite();
    $core = evo();

    PaywallTestCore::$config = ['enable_cache' => 1, 'cache_type' => 1];
    $core->documentObject = ['cacheable' => 1];
    // Called from here, not from outputContent(): may be cached, whatever documentOutput holds.
    $core->documentOutput = '<html>first pass</html>';
    expect($site->buildingPageCache())->toBeTrue();

    $core->documentObject = ['cacheable' => 0];
    expect($site->buildingPageCache())->toBeFalse();

    $core->documentObject = ['cacheable' => 1];
    PaywallTestCore::$config = ['enable_cache' => 0];
    expect($site->buildingPageCache())->toBeFalse();

    expect(EvoSite::inUncachedPass([['function' => 'outputContent', 'class' => 'EvolutionCMS\Core']]))->toBeTrue()
        ->and(EvoSite::inUncachedPass([['function' => 'evalSnippets', 'class' => 'EvolutionCMS\Core'], ['function' => 'outputContent', 'class' => PaywallTestCore::class]]))->toBeTrue()
        ->and(EvoSite::inUncachedPass([['function' => 'outputContent', 'class' => 'Some\Other\Renderer']]))->toBeFalse()
        ->and(EvoSite::inUncachedPass([['function' => 'outputContent']]))->toBeFalse()
        ->and(EvoSite::inUncachedPass([['function' => 'prepareResponse', 'class' => 'EvolutionCMS\Core']]))->toBeFalse();
});

it('never writes the full text into the page cache, from a cached call by an entitled reader', function (int $cacheType) {
    $config = pwLevelSets()['five levels'][0];
    pwBoot($config);
    PwState::$app->instance(Site::class, new EvoSite());
    PaywallTestCore::$snippets = aPaywallServiceProvider::snippets(PwState::$app);
    PaywallTestCore::$config = ['enable_cache' => 1, 'cache_type' => $cacheType];
    PaywallTestCore::$webUser = pwUserAt($config, 'enterprise');
    $core = evo();
    $core->documentObject = pwDocumentObject(pwDocument('Long read', pwArticle(), 'pro')) + ['cacheable' => 1];
    $core->documentObject['cacheable'] = 1;

    // Cached call: the first parse runs it, and its result is the page cache.
    $core->prepareResponse('<main>[[aPaywallContent]]</main>');
    $core->outputContent();
    expect($core->documentContent)->not->toContain('SECRET-BODY-MARKER')->toContain('First paragraph')
        ->and($core->documentOutput)->not->toContain('SECRET-BODY-MARKER')
        ->and(PaywallTestCore::$events[0][2])->toContain('must be called uncached');

    // Uncached call: the cache keeps the tag, the response gets the text.
    $core->prepareResponse('<main>[!aPaywallContent!]</main>');
    $core->outputContent();
    expect($core->documentContent)->toBe('<main>[!aPaywallContent!]</main>')
        ->and($core->documentOutput)->toBe('<main>' . pwArticle() . '</main>');
})->with(['cache_type 1' => [1], 'cache_type 2' => [2]]);

it('finds only published documents', function () {
    pwBoot(pwLevelSets()['two levels'][0]);
    $site = new EvoSite();
    $doc = pwDocument('Published', 'x');
    $draft = pwDocument('Draft', 'x', null, false, [], false);

    expect($site->publishedDocument($doc))->toBe(['id' => $doc, 'title' => 'Published', 'url' => '/page-' . $doc . '.html'])
        ->and($site->publishedDocument($draft))->toBeNull()
        ->and($site->publishedDocument(0))->toBeNull();
});

it('registers and boots on the container, adding the snippets and listeners', function () {
    $config = pwLevelSets()['five levels'][0];
    pwBoot($config);
    $app = PwState::$app;
    $app->instance('config', new Illuminate\Config\Repository([]));

    $provider = new aPaywallServiceProvider($app);
    $provider->register();
    $provider->boot();

    expect(array_keys(PaywallTestCore::$snippets))->toBe(['aPaywallContent', 'aPaywallUpsell', 'aPaywallAds', 'aPaywallLock', 'aPaywallLevel', 'aPaywallDownloads', 'aPaywallWithdrawal', 'aPaywallPastDue'])
        ->and(config('cms.settings.aPaywall.tv'))->toBe('access_level')
        ->and(config('cms.settings.aPaywall.levels'))->toHaveCount(3)
        ->and($app->make(Site::class))->toBe(PwState::$site)
        ->and($app['events']->hasListeners('evolution.OnWebPageInit'))->toBeTrue()
        ->and($app['events']->hasListeners('evolution.OnMakePageCacheKey'))->toBeTrue()
        ->and($app['events']->hasListeners('eloquent.created: ' . Listeners::MEMBER_GROUP))->toBeTrue();

    // The example levels of the shipped configuration are in force now.
    expect(PaywallTestCore::$snippets['aPaywallLevel'](['field' => 'label']))->toBe($app->make(Paywall::class)->levels()->lowest()->label);
});

it('checks the levels against the EVO groups from the command line', function (array $levels, int $exit, string $expected) {
    pwBoot(pwLevelSets()['five levels'][0]);
    PwState::$app->make('config')->set('cms.settings.aPaywall.levels', $levels);
    DB::table('membergroup_names')->where('name', 'Team admins')->delete();

    $command = new CheckCommand();
    $command->setLaravel(PwState::$app);
    $output = new BufferedOutput();

    expect($command->run(new ArrayInput([]), $output))->toBe($exit)
        ->and($output->fetch())->toContain($expected);
})->with([
    'valid' => [[['code' => 'basic', 'rank' => 0], ['code' => 'plus', 'rank' => 1, 'group' => 'Plus readers']], 0, 'aPaywall: 2 levels, lowest first: basic < plus.'],
    'missing group' => [pwLevelSets()['five levels'][0], 1, 'level "team": EVO user group "Team admins" does not exist'],
    'invalid' => [[['code' => 'basic', 'rank' => 0], ['code' => 'plus', 'rank' => 0, 'group' => 'Plus readers']], 1, 'rank 0 is used by more than one level'],
]);

it('checks that published levels and plans map to configured levels', function () {
    pwBoot(pwLevelSets()['five levels'][0]);
    PwState::$app->make('config')->set('cms.settings.aPaywall.subscriptions', ['from_plans' => ['studio-yearly' => 'platinum'], 'from_levels' => ['studio' => 'platinum']]);
    $command = new CheckCommand();
    $command->setLaravel(PwState::$app);
    $output = new BufferedOutput();

    expect($command->run(new ArrayInput([]), $output))->toBe(1)
        ->and($output->fetch())->toContain('`subscriptions.from_levels`: "studio" must map to one of the levels basic, plus')
        ->toContain('`subscriptions.from_plans`: "studio-yearly" must map to one of the levels');
});

it('keeps pages and user saves working before the migration has run', function () {
    $config = pwLevelSets()['two levels'][0];
    pwBoot($config);
    Listeners::register(PwState::$app['events'], PwState::$app);
    Schema::drop(AccessRevision::TABLE);
    $user = pwUserAt($config, 'member');
    $_SESSION = ['webValidated' => 1, 'webInternalKey' => $user, 'webDocgroups' => [999]];

    // The groups check needs no revision table: the stale group is still dropped.
    PwState::$app['events']->dispatch('evolution.OnWebPageInit', [[]]);
    PwState::$app['events']->dispatch('evolution.OnUserFormSave', [['userid' => $user]]);
    MemberGroup::query()->create(['user_group' => pwGroup('Newsletter'), 'member' => $user]);

    expect($_SESSION['webDocgroups'])->toBe([pwDocGroupOf('Members')])
        ->and(PwState::$site->warnings)->toHaveCount(2)
        ->and(PwState::$site->warnings[0])->toStartWith('aPaywall: ');
    unset($_SESSION);
});

it('names no private document that no level opens on the unauthorized page', function () {
    $config = pwLevelSets()['two levels'][0];
    pwBoot($config);
    $staff = pwDocument('Staff handbook', 'x', null, true, [98]);

    expect(PwState::$app->make(RefusedPage::class)->render((string) $staff))
        ->not->toContain('Staff handbook')
        ->toContain('data-paywall-level="member"');
});

it('builds route URLs under the base URL and reads the request path and form token from the session', function () {
    pwBoot(pwLevelSets()['two levels'][0]);
    $site = new EvoSite();

    PaywallTestCore::$config = ['base_url' => '/shop/'];
    expect($site->routeUrl('paywall/download/abc'))->toBe('/shop/paywall/download/abc');
    PaywallTestCore::$config = ['base_url' => '/'];
    expect($site->routeUrl('/paywall/credit'))->toBe('/paywall/credit');

    $_SERVER['REQUEST_URI'] = '/account/?tab=2';
    expect($site->requestUri())->toBe('/account/?tab=2');
    $_SERVER['REQUEST_URI'] = '//evil.example/';
    expect($site->requestUri())->toBe('/');
    unset($_SERVER['REQUEST_URI']);
    expect($site->requestUri())->toBe('/');

    $_SESSION = [];
    $token = $site->csrfToken();
    expect($token)->toMatch('/^[0-9a-f]{64}$/')
        ->and($site->csrfToken())->toBe($token)
        ->and(Elcreator\aPaywall\Http\FormToken::valid($_SESSION, $token))->toBeTrue()
        ->and(Elcreator\aPaywall\Http\FormToken::valid($_SESSION, strtoupper($token)))->toBeFalse()
        ->and(Elcreator\aPaywall\Http\FormToken::valid([], $token))->toBeFalse();
    unset($_SESSION);
    expect($site->csrfToken())->toBe('');
});
