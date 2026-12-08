<?php

namespace Elcreator\aPaywall\Http;

use Elcreator\aPaywall\Access\SessionRefresher;
use Elcreator\aPaywall\Downloads\Downloads;
use Elcreator\aPaywall\Downloads\FileStore;
use Elcreator\aPaywall\Support\Site;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * `GET paywall/download/{token}`. A Laravel route never reaches the core's parser, so the session
 * groups are refreshed here (W01's SessionRefresher), and the right is read from the database on
 * every request. Every refusal is the same 403, whatever the reason.
 */
final class DownloadController
{
    /** @param FileStore|\Closure(): FileStore $store */
    public function __construct(
        private readonly Downloads $downloads,
        private FileStore|\Closure $store,
        private readonly SessionRefresher $refresher,
        private readonly Site $site,
    ) {
    }

    public function __invoke(#[\SensitiveParameter] string $token): Response
    {
        try {
            if (isset($_SESSION) && is_array($_SESSION)) {
                $this->refresher->refresh($_SESSION);
            }

            $target = $this->downloads->resolve($token, $this->site->userId());

            if ($target === null) {
                return self::plain(403, 'Forbidden');
            }

            $store = $this->store instanceof \Closure ? ($this->store = ($this->store)()) : $this->store;
            $size = $store->size($target['path']);
            $stream = $size === null ? null : $store->stream($target['path']);
        } catch (\Throwable $e) {
            // Before the migration, with a broken configuration or key: refused like any other request.
            $this->site->logWarning('aPaywall: a download was refused: ' . $e->getMessage());

            return self::plain(403, 'Forbidden');
        }

        if ($stream === null) {
            $this->site->logWarning('aPaywall: file "' . $target['key'] . '" of ' . $target['product']->sku . ' is missing from the download store.');

            return self::plain(404, 'Not Found');
        }

        $response = new StreamedResponse(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, self::headers() + [
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => (string) $size,
        ]);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition('attachment', $target['name'], self::ascii($target['name'])));

        return $response;
    }

    /** @return array<string, string> */
    private static function headers(): array
    {
        return [
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow',
            // The token is in the URL: keep it out of Referer headers.
            'Referrer-Policy' => 'no-referrer',
        ];
    }

    private static function plain(int $status, string $text): Response
    {
        return new Response($text, $status, self::headers() + ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    private static function ascii(string $name): string
    {
        $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name);

        return $ascii === null || trim($ascii, '_') === '' ? 'download' : $ascii;
    }
}
