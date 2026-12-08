<?php

namespace Elcreator\aPaywall\Support;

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

        // The page cache is written from the first parse; the uncached ([!...!]) pass runs in outputContent(),
        // which sets documentOutput first.
        return (int) ($evo->documentGenerated ?? 0) === 1
            && (int) ($evo->documentObject['cacheable'] ?? 0) === 1
            && (int) $evo->getConfig('enable_cache', 0) !== 0
            && (string) ($evo->documentOutput ?? '') === '';
    }

    public function disableConditional(): void
    {
        evo()->useConditional = false;
    }

    public function logWarning(string $message): void
    {
        evo()->logEvent(0, 2, htmlspecialchars($message, ENT_QUOTES, 'UTF-8'), 'aPaywall');
    }
}
