<?php

namespace Elcreator\aPaywall\Support;

use Elcreator\aPaywall\Http\FormToken;
use Illuminate\Support\Facades\DB;

/** Site on top of the Evolution CMS core. */
final class EvoSite implements Site
{
    public function userId(): int
    {
        return (int) evo()->getLoginUserID('web');
    }

    public function document(): array
    {
        $document = evo()->documentObject ?? [];

        return is_array($document) ? $document : [];
    }

    public function config(string $key, mixed $default = null): mixed
    {
        return evo()->getConfig($key, $default);
    }

    public function chunk(string $name): ?string
    {
        if ($name === '') {
            return null;
        }
        $chunk = evo()->getChunk($name);

        return is_string($chunk) && $chunk !== '' ? $chunk : null;
    }

    public function parse(string $template, array $placeholders): string
    {
        return (string) evo()->parseText($template, $placeholders);
    }

    public function url(int|string $target, array $query = []): string
    {
        $queryString = http_build_query($query);

        if (is_int($target) || ctype_digit((string) $target)) {
            return (int) $target > 0 ? (string) evo()->makeUrl((int) $target, '', $queryString) : '';
        }

        $path = LocalUrl::path((string) $target);

        return $path === '' ? '' : $path . ($queryString === '' ? '' : (str_contains($path, '?') ? '&' : '?') . $queryString);
    }

    public function publishedDocument(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $row = DB::table('site_content')->where('id', $id)->where('published', 1)->where('deleted', 0)
            ->first(['id', 'pagetitle']);

        return $row === null ? null : ['id' => (int) $row->id, 'title' => (string) $row->pagetitle, 'url' => $this->url((int) $row->id)];
    }

    public function buildingPageCache(): bool
    {
        $evo = evo();

        if ((int) $evo->getConfig('enable_cache', 0) === 0 || (int) ($evo->documentObject['cacheable'] ?? 0) !== 1) {
            return false;
        }

        return !self::inUncachedPass(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS));
    }

    /**
     * Whether the call stack runs through Core::outputContent(). That is the only place the core
     * turns `[!...!]` into tags and parses them, and what it parses goes to the response only: the
     * page cache gets `documentContent`, the result of the first parse in prepareResponse().
     * Anything else (the first parse, a cached call inside another snippet) may be cached.
     *
     * @param list<array<string, mixed>> $trace
     */
    public static function inUncachedPass(array $trace): bool
    {
        $core = defined('EVO_CLASS') ? ltrim((string) EVO_CLASS, '\\') : '';

        foreach ($trace as $frame) {
            $class = (string) ($frame['class'] ?? '');

            if (($frame['function'] ?? '') === 'outputContent' && $class !== ''
                && (is_a($class, 'EvolutionCMS\\Core', true) || ($core !== '' && is_a($class, $core, true)))) {
                return true;
            }
        }

        return false;
    }

    public function disableConditional(): void
    {
        evo()->useConditional = false;
    }

    public function logWarning(string $message): void
    {
        evo()->logEvent(0, 2, htmlspecialchars($message, ENT_QUOTES, 'UTF-8'), 'aPaywall');
    }

    public function routeUrl(string $path): string
    {
        $base = (string) evo()->getConfig('base_url', defined('MODX_BASE_URL') ? MODX_BASE_URL : '/');

        return '/' . trim($base, '/') . (trim($base, '/') === '' ? '' : '/') . ltrim($path, '/');
    }

    public function requestUri(): string
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '/';

        return is_string($uri) && str_starts_with($uri, '/') && !str_starts_with($uri, '//') ? $uri : '/';
    }

    public function csrfToken(): string
    {
        if (!isset($_SESSION) || !is_array($_SESSION)) {
            return '';
        }

        return FormToken::issue($_SESSION);
    }
}
