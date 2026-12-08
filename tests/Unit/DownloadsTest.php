<?php

use Elcreator\aPaywall\Access\SessionRefresher;
use Elcreator\aPaywall\Credits\Credits;
use Elcreator\aPaywall\Downloads\DiskFileStore;
use Elcreator\aPaywall\Downloads\DownloadKey;
use Elcreator\aPaywall\Downloads\Downloads;
use Elcreator\aPaywall\Downloads\DownloadsBlock;
use Elcreator\aPaywall\Downloads\LinkSigner;
use Elcreator\aPaywall\Downloads\LocalFileStore;
use Elcreator\aPaywall\Http\CreditController;
use Elcreator\aPaywall\Http\DownloadController;
use Elcreator\aPaywall\Http\FormToken;
use Elcreator\aPaywall\Purchases\PurchaseReconciler;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** @return array{0: Response, 1: string} the response and the body it streams */
function pwDownload(string $url): array
{
    $response = PwState::$app->make(DownloadController::class)(substr($url, strlen('/paywall/download/')));
    ob_start();
    $response->sendContent();

    return [$response, (string) ob_get_clean()];
}

/** Signs in a web user the way the core's session does. */
function pwSignIn(int $userId): void
{
    PwState::$site->userId = $userId;
    $_SESSION = $userId > 0 ? ['webValidated' => 1, 'webInternalKey' => $userId, 'webDocgroups' => []] : [];
}

function pwBuy(int $userId, array $skus, string $id = '501'): void
{
    PwState::$app->make(PurchaseReconciler::class)->apply(pwOrder($userId, $skus, id: $id));
}

it('signs download tokens that name a user, SKU and file key and expire', function () {
    $now = 1_800_000_000;
    $signer = new LinkSigner(static fn () => str_repeat('k', 32), static function () use (&$now): int {
        return $now;
    });
    $token = $signer->token(7, 'PACK-ALPHA', 'zip', 600);

    expect(preg_match('/^' . LinkSigner::PATTERN . '$/', $token))->toBe(1)
        ->and($signer->verify($token))->toBe(['user' => 7, 'sku' => 'PACK-ALPHA', 'file' => 'zip', 'expires' => $now + 600])
        ->and($signer->verify($token . 'x'))->toBeNull()
        ->and($signer->verify('x' . $token))->toBeNull()
        ->and($signer->verify(str_repeat('a', 500)))->toBeNull()
        ->and((new LinkSigner(static fn () => str_repeat('o', 32), static fn () => $now))->verify($token))->toBeNull();

    $now += 601;
    expect($signer->verify($token))->toBeNull();
});

it('takes the link key from the configuration or generates one key and keeps it', function () {
    pwBoot(pwLevelSets()['two levels'][0]);
    $db = DB::connection();

    expect((new DownloadKey($db, str_repeat('0f', 32)))->bytes())->toBe(str_repeat("\x0f", 32))
        ->and((new DownloadKey($db, 'base64:' . base64_encode(str_repeat('z', 32))))->bytes())->toBe(str_repeat('z', 32))
        ->and(fn () => (new DownloadKey($db, 'too-short'))->bytes())->toThrow(RuntimeException::class, 'downloads.key must be 32 random bytes');

    $first = (new DownloadKey($db))->bytes();

    expect(strlen($first))->toBe(32)
        ->and((new DownloadKey($db))->bytes())->toBe($first)
        ->and(DB::table('paywall_secrets')->count())->toBe(1);
});

it('lists the downloads of the signed-in buyer with working links', function (array $levels) {
    pwShop($levels);
    $buyer = pwUser();
    pwSignIn($buyer);
    pwBuy($buyer, ['PACK-BETA', 'COURSE-X']);

    $entries = PwState::$app->make(Downloads::class)->entries($buyer);

    expect(array_column($entries, 'sku'))->toBe(['PACK-BETA'])
        ->and(array_column($entries[0]['files'], 'name'))->toBe(['beta.zip', 'Beta guide é.pdf']);

    [$response, $body] = pwDownload($entries[0]['files'][1]['url']);

    expect($response->getStatusCode())->toBe(200)
        ->and($body)->toBe('FILE:packs/Beta guide é.pdf')
        ->and($response->headers->get('Content-Disposition'))->toContain('attachment')->toContain("filename*=utf-8''Beta%20guide%20%C3%A9.pdf")
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
        ->and($response->headers->get('Content-Length'))->toBe((string) strlen('FILE:packs/Beta guide é.pdf'))
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer');
})->with(pwLevelSets());

it('answers 403 alike to a refunded right, another user, a visitor, a forged or expired link', function () {
    pwShop(pwLevelSets()['five levels'][0]);
    $buyer = pwUser();
    pwSignIn($buyer);
    pwBuy($buyer, ['PACK-ALPHA']);
    $url = PwState::$app->make(Downloads::class)->entries($buyer)[0]['files'][0]['url'];
    $signer = PwState::$app->make(LinkSigner::class);

    expect(pwDownload($url)[0]->getStatusCode())->toBe(200);

    pwSignIn(pwUser());
    expect(pwDownload($url)[0]->getStatusCode())->toBe(403);

    pwSignIn(0);
    expect(pwDownload($url)[0]->getStatusCode())->toBe(403);

    pwSignIn($buyer);
    expect(pwDownload('/paywall/download/' . $signer->token($buyer, 'PACK-ALPHA', 'other', 60))[0]->getStatusCode())->toBe(403)
        ->and(pwDownload('/paywall/download/' . $signer->token($buyer, 'PACK-BETA', 'zip', 60))[0]->getStatusCode())->toBe(403)
        ->and(pwDownload('/paywall/download/' . (new LinkSigner(PwState::$app->make(DownloadKey::class), static fn () => time() - 3600))->token($buyer, 'PACK-ALPHA', 'zip', 60))[0]->getStatusCode())->toBe(403)
        ->and(pwDownload($url . 'A')[0]->getStatusCode())->toBe(403);

    // Scenario 14: the manager refunds the order; the very same link now answers 403.
    PwState::$app->make(PurchaseReconciler::class)->refunded('scommerce', '501', 'live');
    [$refused, $body] = pwDownload($url);

    expect($refused->getStatusCode())->toBe(403)
        ->and($body)->toBe('Forbidden')
        ->and($refused->headers->get('Cache-Control'))->toContain('no-store');
});

it('refreshes the session groups on the download route, which skips the core parser', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    $buyer = pwUser();
    pwSignIn($buyer);
    pwBuy($buyer, ['COURSE-Y']);
    $url = PwState::$app->make(Downloads::class)->entries($buyer)[0]['files'][0]['url'];

    pwDownload($url);

    expect($_SESSION['webDocgroups'])->toBe([pwDocGroupOf('Course Y readers')])
        ->and($_SESSION[SessionRefresher::SESSION_KEY]['user'])->toBe($buyer);
});

it('answers 404 when a configured file is missing from the store', function () {
    $root = pwShop(pwLevelSets()['two levels'][0]);
    $buyer = pwUser();
    pwSignIn($buyer);
    pwBuy($buyer, ['PACK-ALPHA']);
    unlink($root . '/packs/alpha.zip');

    expect(pwDownload(PwState::$app->make(Downloads::class)->entries($buyer)[0]['files'][0]['url'])[0]->getStatusCode())->toBe(404)
        ->and(PwState::$site->warnings[0])->toContain('file "zip" of PACK-ALPHA is missing');
});

it('lets readers at a product level download it until they lose the level', function (array $levels) {
    pwShop($levels);
    $top = pwUserAt($levels, Elcreator\aPaywall\Levels\Levels::fromConfig($levels)->highest()->code);
    pwSignIn($top);
    $entries = PwState::$app->make(Downloads::class)->entries($top);

    expect(array_column($entries, 'sku'))->toBe(['PACK-LIB'])
        ->and(pwDownload($entries[0]['files'][0]['url'])[0]->getStatusCode())->toBe(200);

    DB::table('member_groups')->where('member', $top)->delete();
    expect(pwDownload($entries[0]['files'][0]['url'])[0]->getStatusCode())->toBe(403);
})->with(pwLevelSets());

it('never serves a file outside the store directory', function () {
    $root = pwShop(pwLevelSets()['two levels'][0]);
    file_put_contents(dirname($root) . '/apaywall-outside.txt', 'secret');
    $store = new LocalFileStore($root);

    expect($store->size('../apaywall-outside.txt'))->toBeNull()
        ->and($store->stream('../apaywall-outside.txt'))->toBeNull()
        ->and($store->size('packs'))->toBeNull()
        ->and($store->size('packs/alpha.zip'))->toBe(strlen('FILE:packs/alpha.zip'))
        ->and((new LocalFileStore($root . '/missing'))->size('packs/alpha.zip'))->toBeNull();

    unlink(dirname($root) . '/apaywall-outside.txt');
});

it('reads files from a filesystem disk instead of the directory', function () {
    $root = pwShop(pwLevelSets()['two levels'][0]);
    $local = new League\Flysystem\Local\LocalFilesystemAdapter($root);
    $store = new DiskFileStore(static fn () => new Illuminate\Filesystem\FilesystemAdapter(new League\Flysystem\Filesystem($local), $local));
    $stream = $store->stream('packs/alpha.zip');

    expect($store->size('packs/alpha.zip'))->toBe(strlen('FILE:packs/alpha.zip'))
        ->and(stream_get_contents($stream))->toBe('FILE:packs/alpha.zip')
        ->and($store->size('packs/none.zip'))->toBeNull()
        ->and($store->stream('packs/none.zip'))->toBeNull();
});

it('renders the downloads block for the reader only, never into the page cache', function () {
    pwShop(pwLevelSets()['five levels'][0]);
    $block = PwState::$app->make(DownloadsBlock::class);
    $buyer = pwUser();
    pwBuy($buyer, ['PACK-ALPHA'], '501');
    pwBuy($buyer, ['RAW-ONE'], '502');

    expect($block->render())->toBe('');

    pwSignIn($buyer);
    $html = $block->render();

    expect($html)->toContain('data-sku="PACK-ALPHA"')->toContain('data-sku="RAW-ONE"')
        ->toContain('href="/paywall/download/')->toContain('>alpha.zip</a>')
        ->not->toContain('paywall-credits')
        ->and(PwState::$headers)->toContain('Vary: Cookie')
        ->and($block->render(['order' => '502']))->toContain('data-sku="RAW-ONE"')->not->toContain('PACK-ALPHA')
        ->and($block->render(['order' => '999']))->toContain('paywall-downloads-empty')->toContain('once the payment is confirmed')
        ->and($block->render(['order' => '502 or 1=1']))->toContain('data-sku="PACK-ALPHA"');

    // Another reader's order id shows nothing of it.
    pwSignIn(pwUser());
    expect($block->render(['order' => '501']))->not->toContain('PACK-ALPHA');

    PwState::$site->buildingPageCache = true;
    pwSignIn($buyer);
    expect($block->render())->toBe('')
        ->and(PwState::$site->warnings)->toContain('aPaywall: [[aPaywallDownloads]] was called cached; call it uncached as [!aPaywallDownloads!].');
});

it('offers products for credits with a CSRF form returning to the page', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    $user = pwUser();
    pwSignIn($user);
    pwBuy($user, ['PACK-BETA']);
    PwState::$site->requestUri = '/account/?tab=1&paywall_credit=spent';
    $block = PwState::$app->make(DownloadsBlock::class);

    expect($block->render(['credit' => '1']))->toContain('Download credits: 0.')->not->toContain('<form');

    pwCredits($user, 1);
    $_GET['paywall_credit'] = 'spent';
    $html = $block->render(['credit' => '1']);
    unset($_GET['paywall_credit']);

    expect($html)->toContain('Download credits: 1.')->toContain('lapse on')
        ->toContain('data-result="spent"')->toContain('the pack is yours to keep')
        ->toContain('data-sku="PACK-ALPHA"')->toContain('data-sku="COURSE-Y"')
        ->not->toContain('paywall-credit-offer" data-sku="PACK-BETA"')
        ->not->toContain('paywall-credit-offer" data-sku="RAW-ONE"')
        ->toContain('action="/paywall/credit"')
        ->toContain('name="_token" value="' . $_SESSION[FormToken::SESSION_KEY] . '"')
        ->toContain('name="return" value="/account/?tab=1&amp;"')
        ->toContain('Get with credit');
});

it('spends a credit from the form and returns to a site path only', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    $user = pwUser();
    pwSignIn($user);
    pwCredits($user, 1);
    $controller = PwState::$app->make(CreditController::class);
    $token = FormToken::issue($_SESSION);

    // A cross-site post carries no token, or a wrong one: nothing is spent.
    expect($controller(['sku' => 'PACK-ALPHA'])->headers->get('Location'))->toBe('/?paywall_credit=expired')
        ->and($controller(['sku' => 'PACK-ALPHA', '_token' => str_repeat('0', 64)])->headers->get('Location'))->toBe('/?paywall_credit=expired')
        ->and(PwState::$app->make(Credits::class)->balance($user))->toBe(1);

    $spent = $controller(['sku' => 'pack-alpha', '_token' => $token, 'return' => '/account/?tab=1&paywall_credit=x#top']);
    $again = $controller(['sku' => 'PACK-BETA', '_token' => $token, 'return' => 'https://evil.example/']);
    $odd = $controller(['sku' => ['x'], '_token' => $token, 'return' => '//evil.example/']);

    expect($spent->getStatusCode())->toBe(303)
        ->and($spent->headers->get('Location'))->toBe('/account/?tab=1&paywall_credit=spent')
        ->and($again->headers->get('Location'))->toBe('/?paywall_credit=no_credits')
        ->and($odd->headers->get('Location'))->toBe('/?paywall_credit=unknown_product')
        ->and(PwState::$app->make(Credits::class)->balance($user))->toBe(0);

    pwSignIn(0);
    $_SESSION = [];
    expect($controller(['sku' => 'PACK-BETA', '_token' => FormToken::issue($_SESSION)])->headers->get('Location'))->toBe('/?paywall_credit=guest');
});

it('refuses downloads and credits and renders nothing before the migration has run', function () {
    pwShop(pwLevelSets()['two levels'][0], ['downloads' => ['key' => '']]);
    $user = pwUser();
    pwSignIn($user);
    $url = '/paywall/download/' . (new LinkSigner(static fn () => str_repeat('k', 32)))->token($user, 'PACK-ALPHA', 'zip', 60);

    foreach (['paywall_entitlements', 'paywall_orders', 'paywall_credit_grants', 'paywall_withdrawal_consents', 'paywall_secrets'] as $table) {
        Illuminate\Support\Facades\Schema::drop($table);
    }

    $snippets = Elcreator\aPaywall\aPaywallServiceProvider::snippets(PwState::$app);
    $credit = PwState::$app->make(CreditController::class)(['sku' => 'PACK-ALPHA', '_token' => FormToken::issue($_SESSION)]);

    expect($snippets['aPaywallDownloads'](['credit' => '1']))->toBe('')
        ->and(pwDownload($url)[0]->getStatusCode())->toBe(403)
        ->and($credit->headers->get('Location'))->toBe('/?paywall_credit=unavailable')
        ->and(PwState::$site->warnings)->toHaveCount(3)
        ->and(PwState::$site->warnings[0])->toStartWith('aPaywall: ');
});

it('refuses a download whose key is malformed with the same 403', function () {
    pwShop(pwLevelSets()['two levels'][0], ['downloads' => ['key' => 'not-a-key']]);
    $user = pwUser();
    pwSignIn($user);
    pwBuy($user, ['PACK-ALPHA']);

    expect(pwDownload('/paywall/download/x.' . str_repeat('a', 43))[0]->getStatusCode())->toBe(403)
        ->and(Elcreator\aPaywall\aPaywallServiceProvider::snippets(PwState::$app)['aPaywallDownloads']([]))->toBe('')
        ->and(PwState::$site->warnings[0])->toContain('downloads.key must be 32 random bytes');
});

it('refuses a download of a right stored for an environment the site does not serve', function () {
    pwShop(pwLevelSets()['two levels'][0]);
    $buyer = pwUser();
    pwSignIn($buyer);
    DB::table('paywall_entitlements')->insert(['user_id' => $buyer, 'sku' => 'PACK-ALPHA', 'origin' => 'order', 'order_source' => 'scommerce',
        'order_id' => '900', 'environment' => 'test', 'group_name' => '', 'group_added' => false, 'granted_at' => date('Y-m-d H:i:s')]);

    expect(pwDownload('/paywall/download/' . PwState::$app->make(LinkSigner::class)->token($buyer, 'PACK-ALPHA', 'zip', 60))[0]->getStatusCode())->toBe(403);
});

