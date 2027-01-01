<?php

/**
 * One of two processes that share a PHP session, run by DownloadsTest:
 * `download` serves a file through the real controller and stays in its body until `go` exists;
 * `page` is another page of the same buyer.
 */

use Elcreator\aPaywall\Downloads\Downloads;
use Elcreator\aPaywall\Downloads\FileStore;
use Elcreator\aPaywall\Http\DownloadController;
use Elcreator\aPaywall\Purchases\PurchaseReconciler;
use Symfony\Component\HttpFoundation\Request;

[, $role, $dir] = $argv;

ini_set('session.save_handler', 'files');
ini_set('session.use_cookies', '0');
ini_set('session.use_strict_mode', '0');
session_cache_limiter('');
session_save_path($dir);
session_id('apaywalltest');

/** Written under another name first, so a reader never sees half of it. */
function report(string $file, string $text): void
{
    file_put_contents($file . '.tmp', $text);
    rename($file . '.tmp', $file);
}

if ($role === 'page') {
    session_start();
    $seen = ['refreshed' => isset($_SESSION['aPaywallRevision']), 'signedIn' => $_SESSION['webValidated'] ?? 0];
    $_SESSION['page_was_here'] = true;
    session_write_close();
    report($dir . '/page-done', json_encode($seen));
    exit;
}

require dirname(__DIR__) . '/bootstrap.php';

final class SlowStream
{
    public static string $dir = '';

    public $context;

    private bool $read = false;

    public function stream_open(): bool
    {
        return true;
    }

    public function stream_read(): string
    {
        report(self::$dir . '/sending', '');

        for ($end = time() + 60; !is_file(self::$dir . '/go') && time() < $end; usleep(20_000)) {
            clearstatcache();
        }

        $this->read = true;

        return 'SLOW';
    }

    public function stream_eof(): bool
    {
        return $this->read;
    }

    public function stream_stat(): array
    {
        return [];
    }
}

SlowStream::$dir = $dir;
stream_wrapper_register('slow', SlowStream::class);

session_start();
pwShop(pwLevelSets()['two levels'][0]);
$buyer = pwUser();
PwState::$site->userId = $buyer;
$_SESSION = ['webValidated' => 1, 'webInternalKey' => $buyer, 'webDocgroups' => []];
PwState::$app->make(PurchaseReconciler::class)->apply(pwOrder($buyer, ['PACK-ALPHA'], id: '501'));
PwState::$app->instance(FileStore::class, new class implements FileStore {
    public function size(string $path): ?int
    {
        return 4;
    }

    public function stream(string $path)
    {
        return fopen('slow://file', 'rb');
    }
});

$url = PwState::$app->make(Downloads::class)->entries($buyer)[0]['files'][0]['url'];
$response = PwState::$app->make(DownloadController::class)(substr($url, strlen('/paywall/download/')), Request::create($url));
ob_start();
$response->sendContent();
report($dir . '/download-done', (string) ob_get_clean());
