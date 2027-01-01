<?php

namespace Elcreator\aPaywall\Http;

use Elcreator\aPaywall\Access\SessionRefresher;
use Elcreator\aPaywall\Downloads\Downloads;
use Elcreator\aPaywall\Downloads\FileStore;
use Elcreator\aPaywall\Downloads\VersionedFileStore;
use Elcreator\aPaywall\Support\Site;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * `GET paywall/download/{token}`. A Laravel route never reaches the core's parser, so the session
 * groups are refreshed here (W01's SessionRefresher), and the right is read from the database on
 * every request, also for the rest of an interrupted download. Every refusal is the same 403,
 * whatever the reason.
 */
final class DownloadController
{
    private const CHUNK = 65536;

    /** @param FileStore|\Closure(): FileStore $store */
    public function __construct(
        private readonly Downloads $downloads,
        private FileStore|\Closure $store,
        private readonly SessionRefresher $refresher,
        private readonly Site $site,
    ) {
    }

    public function __invoke(#[\SensitiveParameter] string $token, Request $request): Response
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
            $etag = $size === null ? null : self::etag($store, $target['path'], $size);

            if ($size !== null && !self::matches($request, $etag)) {
                return self::plain(412, 'Precondition Failed');
            }

            $range = $etag === null ? null : self::range($request, $etag, $size);

            if ($range === false) {
                return self::plain(416, 'Range Not Satisfiable', ['Accept-Ranges' => 'bytes', 'Content-Range' => 'bytes */' . $size]);
            }

            $head = $size !== null && $request->isMethod('HEAD');
            $stream = $size === null || $head ? null : $store->stream($target['path']);

            // Replaced between the two looks: the headers would describe the old file, the bytes would be the new one's.
            if ($stream !== null && $etag !== null && self::etag($store, $target['path'], (int) $store->size($target['path'])) !== $etag) {
                fclose($stream);

                return self::plain(503, 'Service Unavailable', ['Retry-After' => '1']);
            }
        } catch (\Throwable $e) {
            // Before the migration, with a broken configuration or key: refused like any other request.
            $this->site->logWarning('aPaywall: a download was refused: ' . $e->getMessage());

            return self::plain(403, 'Forbidden');
        }

        if ($stream === null && !$head) {
            $this->site->logWarning('aPaywall: file "' . $target['key'] . '" of ' . $target['product']->sku . ' is missing from the download store.');

            return self::plain(404, 'Not Found');
        }

        $start = $range?->start ?? 0;
        $length = $range?->length() ?? $size;
        $headers = self::headers() + ['Content-Type' => 'application/octet-stream', 'Content-Length' => (string) $length];

        if ($etag !== null) {
            $headers += ['Accept-Ranges' => 'bytes', 'ETag' => $etag];
        }

        if ($range !== null) {
            $headers['Content-Range'] = "bytes {$range->start}-{$range->end}/{$size}";
        }

        $response = $stream === null
            ? new Response('', 200, $headers)
            : new StreamedResponse(static fn () => self::send($stream, $start, $length), $range === null ? 200 : 206, $headers);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition('attachment', $target['name'], self::ascii($target['name'])));

        return $response;
    }

    /**
     * Runs after the middleware has stored the session, so closing it here loses nothing. Left open,
     * its lock would hold the buyer's other pages until the download ends.
     *
     * @param resource $stream
     */
    private static function send($stream, int $start, int $length): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        try {
            if ($start > 0 && (!stream_get_meta_data($stream)['seekable'] || @fseek($stream, $start) !== 0)) {
                // A remote stream that cannot seek: read up to the offset, a chunk at a time.
                self::read($stream, $start, static function (string $chunk): void {
                });
            }

            self::read($stream, $length, static function (string $chunk): void {
                echo $chunk;
            });
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param resource $stream
     * @param \Closure(string): void $each
     */
    private static function read($stream, int $bytes, \Closure $each): void
    {
        while ($bytes > 0 && !feof($stream)) {
            $chunk = fread($stream, min(self::CHUNK, $bytes));

            if ($chunk === false || $chunk === '') {
                return;
            }

            $each($chunk);
            $bytes -= strlen($chunk);
        }
    }

    /** The path is part of it: a file key may point to another file after an update of the configuration. */
    private static function etag(FileStore $store, string $path, int $size): ?string
    {
        $version = $store instanceof VersionedFileStore ? $store->version($path) : null;

        return $version === null ? null : '"' . substr(hash('sha256', $path . "\0" . $size . "\0" . $version), 0, 32) . '"';
    }

    /** `If-Match`, which some browsers send to resume. */
    private static function matches(Request $request, ?string $etag): bool
    {
        $header = trim((string) $request->headers->get('If-Match', ''));

        return $header === '' || $header === '*' || ($etag !== null && in_array($etag, array_map('trim', explode(',', $header)), true));
    }

    /** With an `If-Range` of an earlier file (or a date, which is never sent here), the whole file again. */
    private static function range(Request $request, string $etag, int $size): ByteRange|false|null
    {
        $ifRange = trim((string) $request->headers->get('If-Range', ''));

        if (!$request->isMethod('GET') || ($ifRange !== '' && $ifRange !== $etag)) {
            return null;
        }

        return ByteRange::parse((string) $request->headers->get('Range', ''), $size);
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

    /** @param array<string, string> $headers */
    private static function plain(int $status, string $text, array $headers = []): Response
    {
        return new Response($text, $status, $headers + self::headers() + ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    private static function ascii(string $name): string
    {
        $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name);

        return $ascii === null || trim($ascii, '_') === '' ? 'download' : $ascii;
    }
}
