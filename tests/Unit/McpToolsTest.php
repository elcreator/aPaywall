<?php

use Elcreator\aPaywall\Mcp\Operations;
use Elcreator\aPaywall\Mcp\ToolProvider;
use Elcreator\aPaywall\Mcp\Tools;
use Elcreator\aPaywall\Subscriptions\LevelGrants;
use Elcreator\aPaywall\aPaywallServiceProvider;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;

// The tools stand on aFina's MCP layer: without its source they are neither loaded nor tested.
if (APAYWALL_AFINA_PATH !== '') {
    require_once __DIR__ . '/../Support/McpStubs.php';
}

const PW_MCP_MANAGER = 5;

/** @return array{ok: bool, data: array<string, mixed>} the tool's result as eMCP would get it */
function pwMcpCall(string $class, array $args = []): array
{
    $response = (new $class())->handle(new Request($args));

    if ($response instanceof ResponseFactory) {
        return ['ok' => true, 'data' => $response->getStructuredContent()];
    }

    expect($response->isError())->toBeTrue();

    return ['ok' => false, 'data' => json_decode($response->text, true)];
}

beforeEach(function () {
    if (APAYWALL_AFINA_PATH === '') {
        $this->markTestSkipped('aFina source not found: set AFINA_PATH_TEST.');
    }

    pwBoot(pwLevelSets()['five levels'][0]);
    PaywallTestCore::$manager = PW_MCP_MANAGER;
    PaywallTestCore::$permissions = ['afina_view'];
    $_SESSION['mgrRole'] = 2;
});

afterEach(function () {
    unset($_SESSION['mgrRole']);
});

it('registers its read-only tools on the configured server, unless turned off', function () {
    $registry = new EvolutionCMS\eMCP\Services\ToolRegistry();
    PwState::$app->instance(EvolutionCMS\eMCP\Services\ToolRegistry::class, $registry);
    PwState::$app['config']->set('cms.settings.aPaywall.mcp.server', 'members');

    expect(aPaywallServiceProvider::registerMcpTools(PwState::$app))->toBeTrue()
        ->and($registry->toolsFor('members'))->toBe(ToolProvider::TOOLS)
        ->and($registry->rejected)->toBe([]);

    foreach (ToolProvider::TOOLS as $class) {
        expect((new $class())->annotations())->toBe(['readOnlyHint' => true])
            ->and($class::permission())->toBe('afina_view')
            ->and((new $class())->name())->toStartWith('paywall.')
            ->and((new $class())->definitionRevision())->toBe(Operations::revision());
    }

    PwState::$app['config']->set('cms.settings.aPaywall.mcp.enabled', false);
    expect(aPaywallServiceProvider::registerMcpTools(PwState::$app))->toBeFalse();
});

it('refuses every tool without a manager identity or the view permission', function () {
    $user = pwUser();

    PaywallTestCore::$manager = 0;
    expect(pwMcpCall(Tools\LevelTool::class, ['user' => $user])['data']['error'])->toBe('forbidden')
        ->and(pwMcpCall(Tools\HealthTool::class)['data']['error'])->toBe('forbidden');

    PaywallTestCore::$manager = PW_MCP_MANAGER;
    PaywallTestCore::$permissions = ['afina_manage_something_else'];
    expect(pwMcpCall(Tools\LevelTool::class, ['user' => $user])['data']['error'])->toBe('forbidden');

    // The Administrator role has afina_view without an explicit grant, as in aFina.
    $_SESSION['mgrRole'] = 1;
    expect(pwMcpCall(Tools\LevelTool::class, ['user' => $user])['ok'])->toBeTrue();
});

it('answers paywall.level with the level, its sources and a masked e-mail (scenario 18)', function () {
    $user = pwUser('Team admins');
    DB::table('user_attributes')->insert(['internalKey' => $user, 'fullname' => 'Reader', 'email' => 'jane.reader@example.com']);
    $grants = PwState::$app->make(LevelGrants::class);
    $grants->manual($user, 'plus', 'Press pass', 'manager:1');
    $payload = pwMembership($user, 2, 'pro', ['past_due' => true, 'reason' => 'past_due', 'access_until' => '2026-12-17T10:00:00.000Z', 'plan_code' => 'pro-monthly']);
    $change = Elcreator\aPaywall\Subscriptions\MembershipContract::change($payload);
    $grants->applySubscription($change, 'pro');
    pwCredits($user, 3, 'in_1:downloads');
    PwState::$app->make(Elcreator\aPaywall\Credits\Credits::class)->revoke(new Elcreator\aPaywall\Credits\CreditRevocation('in_1:downloads', $user, 'live', 1, 5, 4));

    $result = pwMcpCall(Tools\LevelTool::class, ['user' => $user]);
    $json = json_encode($result['data']);

    expect($result['ok'])->toBeTrue()
        ->and($result['data']['user'])->toBe(['id' => $user, 'email' => 'j***@e***.com'])
        ->and($result['data']['level'])->toBe(['code' => 'team', 'label' => 'Team'])
        ->and($result['data']['level_groups'])->toBe(['Plus readers', 'Pro readers', 'Team admins'])
        ->and($result['data']['added_groups'])->toBe(['Plus readers', 'Pro readers'])
        ->and($result['data']['past_due'])->toBeTrue()
        ->and($result['data']['sources'])->toHaveCount(2)
        ->and($result['data']['sources'][0])->toMatchArray(['source' => 'manual', 'level' => 'plus', 'note' => 'Press pass', 'actor' => 'manager:1'])
        ->and($result['data']['sources'][1])->toMatchArray(['source' => 'subscription', 'ref' => 'live', 'level' => 'pro', 'revision' => 2,
            'past_due' => true, 'access_until' => '2026-12-17T10:00:00Z', 'plan_code' => 'pro-monthly'])
        ->and($result['data']['credits'])->toMatchArray(['balance' => 0])
        ->and($result['data']['credits']['revocations'][0])->toMatchArray(['allowance_id' => 'in_1:downloads', 'revision' => 1, 'asked' => 5, 'proposed' => 4, 'revoked' => 3])
        ->and($json)->not->toContain('jane')->not->toContain('example.com');
});

it('refuses a paywall.level call without a valid or known user', function () {
    expect(pwMcpCall(Tools\LevelTool::class)['data']['error'])->toBe('invalid')
        ->and(pwMcpCall(Tools\LevelTool::class, ['user' => 'jane@example.com'])['data']['error'])->toBe('invalid')
        ->and(pwMcpCall(Tools\LevelTool::class, ['user' => 99999])['data']['error'])->toBe('not_found');
});

it('answers paywall.health with problems, members per level and sources', function () {
    PwState::$app['config']->set('cms.settings.aPaywall.subscriptions.from_levels', ['studio-yearly' => 'platinum']);
    DB::table('membergroup_names')->where('name', 'Enterprise readers')->delete();
    $a = pwUser();
    $b = pwUser('Team readers');
    $grants = PwState::$app->make(LevelGrants::class);
    $grants->applySubscription(Elcreator\aPaywall\Subscriptions\MembershipContract::change(pwMembership($a, 1, 'plus', ['past_due' => true, 'reason' => 'past_due'])), 'plus');
    $grants->manual($b, 'pro', 'Comp', 'manager:1');

    $data = pwMcpCall(Tools\HealthTool::class)['data'];
    $members = array_column($data['levels'], 'members', 'code');

    expect($data['tables'])->each->toBeTrue()
        ->and($data['problems'])->toContain('level "enterprise": EVO user group "Enterprise readers" does not exist')
        ->and(implode("\n", $data['problems']))->toContain('studio-yearly')
        ->and($members)->toBe(['basic' => null, 'plus' => 1, 'pro' => 1, 'team' => 1, 'enterprise' => 0])
        ->and($data['sources'])->toBe([
            ['source' => 'manual', 'ref' => '', 'members' => 1, 'past_due' => 0],
            ['source' => 'subscription', 'ref' => 'live', 'members' => 1, 'past_due' => 1],
        ])
        ->and($data['consumers'])->toBe([]);

    PwState::$app->singleton(Elcreator\aFina\Events\SubscriptionRegistry::class);
    aPaywallServiceProvider::subscribe(PwState::$app);
    PwState::$app->make(Elcreator\aFina\Events\SubscriptionRegistry::class);

    expect(pwMcpCall(Tools\HealthTool::class)['data']['consumers'])->toBe(['apaywall/live/membership.v1']);
});

it('masks e-mail addresses down to their first letters and top-level domain', function (string $email, string $masked) {
    expect(Operations::maskEmail($email))->toBe($masked);
})->with([
    'plain' => ['jane.reader@example.com', 'j***@e***.com'],
    'subdomain' => ['a@mail.example.co.uk', 'a***@m***.uk'],
    'no dot' => ['root@localhost', 'r***@l***'],
    'not an address' => ['jane', '***'],
    'empty' => ['', ''],
]);

it('registers no tools while the package is off', function () {
    $registry = new EvolutionCMS\eMCP\Services\ToolRegistry();
    PwState::$app->instance(EvolutionCMS\eMCP\Services\ToolRegistry::class, $registry);
    PwState::$app['config']->set('cms.settings.aPaywall.enabled', false);

    expect(aPaywallServiceProvider::registerMcpTools(PwState::$app))->toBeFalse()
        ->and($registry->toolsFor('content'))->toBe([]);
});
