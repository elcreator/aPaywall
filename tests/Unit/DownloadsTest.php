<?php

use Elcreator\aPaywall\Access\SessionRefresher;
use Elcreator\aPaywall\Credits\Credits;
use Elcreator\aPaywall\Downloads\DiskFileStore;
use Elcreator\aPaywall\Downloads\DownloadKey;
use Elcreator\aPaywall\Downloads\Downloads;
use Elcreator\aPaywall\Downloads\DownloadsBlock;
use Elcreator\aPaywall\Downloads\FileStore;
use Elcreator\aPaywall\Downloads\LinkSigner;
use Elcreator\aPaywall\Downloads\LocalFileStore;
use Elcreator\aPaywall\Downloads\VersionedFileStore;
use Elcreator\aPaywall\Http\CreditController;
use Elcreator\aPaywall\Http\DownloadController;
use Elcreator\aPaywall\Http\FormToken;
use Elcreator\aPaywall\Purchases\Catalog;
use Elcreator\aPaywall\Purchases\PurchaseReconciler;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @param array<string, string> $headers
 * @return array{0: Response, 1: string} the response and the body it streams
 */
function pwDownload(string $url, array $headers = [], string $method = 'GET'): array
{
    $request = Request::create($url, $method);
    $request->headers->add($headers);
    $response = PwState::$app->make(DownloadController::class)(substr($url, strlen('/paywall/download/')), $request)->prepare($request);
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


/** A buyer of PACK-ALPHA, signed in; the file holds 200 000 bytes that differ at every offset. */
function pwBigFile(): array
{
    // The file is new: see LocalFileStore::fileVersion().
    LocalFileStore::$settleSeconds = 0;
    $root = pwShop(pwLevelSets()['two levels'][0]);
    $buyer = pwUser();
    pwSignIn($buyer);
    pwBuy($buyer, ['PACK-ALPHA']);
    $content = implode('', array_map(static fn (int $i) => sprintf('%08d', $i), range(1, 25_000)));
    file_put_contents($root . '/packs/alpha.zip', $content);
    clearstatcache();

    return [PwState::$app->make(Downloads::class)->entries($buyer)[0]['files'][0]['url'], $content, $root . '/packs/alpha.zip', $buyer];
}

it('sends one byte range and resumes where a download stopped', function (string $range, int $start, int $length) {
    [$url, $content] = pwBigFile();
    [$response, $body] = pwDownload($url, ['Range' => $range]);

    expect($response->getStatusCode())->toBe(206)
        ->and($body === substr($content, $start, $length))->toBeTrue()
        ->and($response->headers->get('Content-Range'))->toBe('bytes ' . $start . '-' . ($start + $length - 1) . '/200000')
        ->and($response->headers->get('Content-Length'))->toBe((string) $length)
        ->and($response->headers->get('Accept-Ranges'))->toBe('bytes')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Content-Disposition'))->toContain('alpha.zip');
})->with([
    'the rest' => ['bytes=70001-', 70_001, 129_999],
    'from the start' => ['bytes=0-', 0, 200_000],
    'a part' => ['bytes=100-70000', 100, 69_901],
    'past the end' => ['bytes=199990-999999', 199_990, 10],
    'the last bytes' => ['bytes=-5', 199_995, 5],
    'more last bytes than there are' => ['bytes=-999999', 0, 200_000],
]);

it('answers 416 to a range outside the file', function (string $range) {
    [$url] = pwBigFile();
    [$response, $body] = pwDownload($url, ['Range' => $range]);

    expect($response->getStatusCode())->toBe(416)
        ->and($response->headers->get('Content-Range'))->toBe('bytes */200000')
        ->and($body)->toBe('Range Not Satisfiable');
})->with(['bytes=200000-', 'bytes=99999999999999999999-', 'bytes=-0']);

it('sends the whole file for several ranges or an invalid one', function (string $range) {
    [$url, $content] = pwBigFile();
    [$response, $body] = pwDownload($url, ['Range' => $range]);

    expect($response->getStatusCode())->toBe(200)
        ->and($body === $content)->toBeTrue()
        ->and($response->headers->has('Content-Range'))->toBeFalse()
        ->and($response->headers->get('Accept-Ranges'))->toBe('bytes');
})->with(['bytes=0-1,5-6', 'bytes=9-5', 'bytes=-', 'items=0-5', 'bytes=a-b']);

it('sends an empty file whole', function () {
    [$url, , $file] = pwBigFile();
    file_put_contents($file, '');
    clearstatcache();
    [$response, $body] = pwDownload($url, ['Range' => 'bytes=0-']);

    expect($response->getStatusCode())->toBe(200)->and($body)->toBe('')
        ->and($response->headers->get('Content-Length'))->toBe('0');
});

it('answers HEAD with the headers of the whole file, without opening it', function () {
    [$url] = pwBigFile();
    $store = new class implements VersionedFileStore {
        public function size(string $path): ?int
        {
            return 200_000;
        }

        public function version(string $path): ?string
        {
            return '1';
        }

        public function stream(string $path)
        {
            throw new LogicException('opened');
        }
    };
    PwState::$app->instance(FileStore::class, $store);
    [$response, $body] = pwDownload($url, ['Range' => 'bytes=5-'], 'HEAD');

    expect($response->getStatusCode())->toBe(200)
        ->and($body)->toBe('')
        ->and($response->headers->get('Content-Length'))->toBe('200000')
        ->and($response->headers->get('Accept-Ranges'))->toBe('bytes')
        ->and($response->headers->get('ETag'))->not->toBeNull()
        ->and($response->headers->has('Content-Range'))->toBeFalse();
});

it('starts again when the file changed since the first part', function () {
    [$url, $content, $file] = pwBigFile();
    $etag = pwDownload($url)[0]->headers->get('ETag');

    expect($etag)->toMatch('/^"[0-9a-f]{32}"$/')
        ->and(pwDownload($url, ['Range' => 'bytes=10-', 'If-Range' => $etag])[0]->getStatusCode())->toBe(206)
        ->and(pwDownload($url, ['Range' => 'bytes=10-', 'If-Match' => '"x", ' . $etag])[0]->getStatusCode())->toBe(206)
        ->and(pwDownload($url, ['Range' => 'bytes=10-', 'If-Range' => 'W/' . $etag])[0]->getStatusCode())->toBe(200)
        ->and(pwDownload($url, ['Range' => 'bytes=10-', 'If-Range' => 'Fri, 01 Jan 2027 00:00:00 GMT'])[0]->getStatusCode())->toBe(200);

    // Same size and, as after a deployment that keeps times, the same modification time.
    $changed = strrev($content);
    $time = filemtime($file);
    file_put_contents($file . '.new', $changed);
    touch($file . '.new', $time);
    rename($file . '.new', $file);
    clearstatcache();
    [$response, $body] = pwDownload($url, ['Range' => 'bytes=10-', 'If-Range' => $etag]);

    expect($response->getStatusCode())->toBe(200)
        ->and($body === $changed)->toBeTrue()
        ->and($response->headers->get('ETag'))->not->toBe($etag)
        ->and(pwDownload($url, ['Range' => 'bytes=10-', 'If-Match' => $etag])[0]->getStatusCode())->toBe(412);
});

it('gives another ETag when the file key points to another file', function () {
    [$url, , $file] = pwBigFile();
    $etag = pwDownload($url)[0]->headers->get('ETag');
    copy($file, dirname($file) . '/alpha-2.zip');
    touch(dirname($file) . '/alpha-2.zip', filemtime($file));
    clearstatcache();
    PwState::$app['config']->set('cms.settings.aPaywall.products.pack-alpha.files.zip', 'packs/alpha-2.zip');
    array_map(PwState::$app->forgetInstance(...), [Catalog::class, Downloads::class, DownloadController::class]);

    $response = pwDownload($url)[0];

    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Content-Disposition'))->toContain('alpha-2.zip')
        ->and($response->headers->get('ETag'))->not->toBe($etag);
});

it('checks the right and the link again for a resume and takes no credit', function () {
    [$url, , , $buyer] = pwBigFile();
    pwCredits($buyer, 1);
    $resume = ['Range' => 'bytes=10-'];

    expect(pwDownload($url)[0]->getStatusCode())->toBe(200)
        ->and(pwDownload($url, $resume)[0]->getStatusCode())->toBe(206)
        ->and(pwDownload($url, $resume)[0]->getStatusCode())->toBe(206)
        ->and(PwState::$app->make(Credits::class)->balance($buyer))->toBe(1);

    $expired = (new LinkSigner(PwState::$app->make(DownloadKey::class), static fn () => time() - 3600))->token($buyer, 'PACK-ALPHA', 'zip', 60);
    expect(pwDownload('/paywall/download/' . $expired, $resume)[0]->getStatusCode())->toBe(403);

    PwState::$app->make(PurchaseReconciler::class)->refunded('scommerce', '501', 'live');
    [$refused, $body] = pwDownload($url, $resume);

    expect($refused->getStatusCode())->toBe(403)->and($body)->toBe('Forbidden')
        ->and($refused->headers->has('Accept-Ranges'))->toBeFalse();
});

it('offers no resume of a file changed a moment ago, where times are all there is', function () {
    [$url, $content] = pwBigFile();
    LocalFileStore::$settleSeconds = 2;
    [$response, $body] = pwDownload($url, ['Range' => 'bytes=10-']);

    expect($response->getStatusCode())->toBe(200)
        ->and($body === $content)->toBeTrue()
        ->and($response->headers->has('Accept-Ranges'))->toBeFalse();
})->skip(PHP_OS_FAMILY === 'Windows', 'Windows compares the content.');

it('resumes from a filesystem disk', function () {
    [$url, $content, $file] = pwBigFile();
    $local = new League\Flysystem\Local\LocalFilesystemAdapter(dirname($file, 2));
    PwState::$app->instance(FileStore::class, new DiskFileStore(static fn () => new Illuminate\Filesystem\FilesystemAdapter(new League\Flysystem\Filesystem($local), $local, ['root' => dirname($file, 2)])));
    [$response, $body] = pwDownload($url, ['Range' => 'bytes=150001-']);

    expect($response->getStatusCode())->toBe(206)
        ->and($body === substr($content, 150_001))->toBeTrue();
});

it('does not join two files when one replaces the other during the request', function () {
    [$url] = pwBigFile();
    PwState::$app->instance(FileStore::class, new class implements VersionedFileStore {
        private string $version = '1';

        public function size(string $path): ?int
        {
            return 3;
        }

        public function version(string $path): ?string
        {
            return $this->version;
        }

        public function stream(string $path)
        {
            $this->version = '2';

            return fopen('data:,new', 'rb');
        }
    });
    [$response, $body] = pwDownload($url, ['Range' => 'bytes=1-']);

    expect($response->getStatusCode())->toBe(503)
        ->and($response->headers->get('Retry-After'))->toBe('1')
        ->and($body)->not->toContain('new')
        ->and(pwDownload($url, ['Range' => 'bytes=1-'])[0]->getStatusCode())->toBe(206);
});

it('tells versions by the checksum of a disk, and not by its time alone', function () {
    $local = new League\Flysystem\Local\LocalFilesystemAdapter(sys_get_temp_dir());
    $disk = static fn (League\Flysystem\FilesystemAdapter $adapter) => new DiskFileStore(new Illuminate\Filesystem\FilesystemAdapter(new League\Flysystem\Filesystem($adapter), $adapter, ['root' => sys_get_temp_dir()]));
    $plain = $this->createStub(League\Flysystem\FilesystemAdapter::class);
    $s3 = $this->createStubForIntersectionOfInterfaces([League\Flysystem\FilesystemAdapter::class, League\Flysystem\ChecksumProvider::class]);
    $s3->method('checksum')->willReturn('abc123');
    $file = tempnam(sys_get_temp_dir(), 'apw');

    expect($disk($plain)->version('a.zip'))->toBeNull()
        ->and($disk($s3)->version('a.zip'))->toBe('abc123')
        ->and($disk($local)->version(basename($file)))->toBe(Elcreator\aPaywall\Downloads\LocalFileStore::fileVersion($file));
    unlink($file);
});

it('resumes from a remote stream that cannot seek', function () {
    [$url, $content, $file] = pwBigFile();
    $local = new League\Flysystem\Local\LocalFilesystemAdapter(dirname($file, 2));
    $disk = new class(new League\Flysystem\Filesystem($local), $local, ['root' => dirname($file, 2)]) extends Illuminate\Filesystem\FilesystemAdapter {
        public function readStream($path)
        {
            return NoSeekStream::open((string) stream_get_contents(parent::readStream($path)));
        }
    };
    PwState::$app->instance(FileStore::class, new DiskFileStore($disk));
    expect(fseek($disk->readStream('packs/alpha.zip'), 5))->toBe(-1);
    [$response, $body] = pwDownload($url, ['Range' => 'bytes=70001-150000']);

    expect($response->getStatusCode())->toBe(206)
        ->and($body === substr($content, 70_001, 80_000))->toBeTrue();
});

it('sends the whole file from a store that cannot tell a version', function () {
    [$url] = pwBigFile();
    PwState::$app->instance(FileStore::class, new class implements FileStore {
        public function size(string $path): ?int
        {
            return 3;
        }

        public function stream(string $path)
        {
            return fopen('data:,abc', 'rb');
        }
    });
    [$response, $body] = pwDownload($url, ['Range' => 'bytes=1-']);

    expect(pwDownload($url, ['If-Match' => '"x"'])[0]->getStatusCode())->toBe(412)
        ->and(pwDownload($url, ['If-Match' => '*'])[0]->getStatusCode())->toBe(200)
        ->and($response->getStatusCode())->toBe(200)
        ->and($body)->toBe('abc')
        ->and($response->headers->has('Accept-Ranges'))->toBeFalse()
        ->and($response->headers->has('ETag'))->toBeFalse();
});

it('lets another page of the buyer open the session during a download', function () {
    $dir = sys_get_temp_dir() . '/apaywall-session-' . bin2hex(random_bytes(4));
    mkdir($dir);
    register_shutdown_function('pwRemoveTree', $dir);
    $run = static function (string $role) use ($dir) {
        $pipes = [];
        $script = dirname(__DIR__) . '/Support/session-lock.php';

        return proc_open([PHP_BINARY, $script, $role, $dir], [['file', $dir . '/in', 'w+'], ['file', $dir . '/' . $role . '.out', 'w'], ['file', $dir . '/' . $role . '.err', 'w']], $pipes);
    };
    $until = static function (string $file, float $seconds) use ($dir): bool {
        for ($end = microtime(true) + $seconds; microtime(true) < $end; usleep(20_000)) {
            clearstatcache();

            if (is_file($dir . '/' . $file)) {
                return true;
            }
        }

        return false;
    };

    $download = $run('download');
    $started = $until('sending', 60);
    $page = $run('page');
    $opened = $until('page-done', 10);
    // Only now may the download end.
    touch($dir . '/go');
    proc_close($download);
    proc_close($page);

    expect($started)->toBeTrue((string) file_get_contents($dir . '/download.err') . file_get_contents($dir . '/download.out'))
        ->and($opened)->toBeTrue('the page waited for the download')
        // What SessionRefresher wrote is there, and the download did not overwrite the page's own value.
        ->and(json_decode((string) file_get_contents($dir . '/page-done'), true))->toBe(['refreshed' => true, 'signedIn' => 1])
        ->and(file_get_contents($dir . '/download-done'))->toBe('SLOW')
        ->and((string) file_get_contents($dir . '/sess_apaywalltest'))->toContain('page_was_here');
});
