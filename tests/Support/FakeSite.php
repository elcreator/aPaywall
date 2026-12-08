<?php

use Elcreator\aPaywall\Support\LocalUrl;
use Elcreator\aPaywall\Support\Site;
use Illuminate\Support\Facades\DB;

/** A Site whose request state the tests set directly. */
final class FakeSite implements Site
{
    public int $userId = 0;

    /** @var array<string, mixed> */
    public array $document = [];

    /** @var array<string, mixed> */
    public array $config = ['cache_type' => 1];

    /** @var array<string, string> */
    public array $chunks = [];

    public bool $buildingPageCache = false;

    public bool $conditionalDisabled = false;

    /** @var list<string> */
    public array $warnings = [];

    public function userId(): int
    {
        return $this->userId;
    }

    public function document(): array
    {
        return $this->document;
    }

    public function config(string $key, mixed $default = null): mixed
    {
        return $this->config[$key] ?? $default;
    }

    public function chunk(string $name): ?string
    {
        return $this->chunks[$name] ?? null;
    }

    public function parse(string $template, array $placeholders): string
    {
        foreach ($placeholders as $key => $value) {
            $template = str_replace('[+' . $key . '+]', (string) $value, $template);
        }

        return $template;
    }

    public function url(int|string $target, array $query = []): string
    {
        $qs = http_build_query($query);

        if (is_int($target) || ctype_digit((string) $target)) {
            return (int) $target > 0 ? '/doc-' . (int) $target . '/' . ($qs === '' ? '' : '?' . $qs) : '';
        }

        $path = LocalUrl::path((string) $target);

        return $path === '' ? '' : $path . ($qs === '' ? '' : '?' . $qs);
    }

    public function publishedDocument(int $id): ?array
    {
        $row = DB::table('site_content')->where('id', $id)->where('published', 1)->where('deleted', 0)->first(['id', 'pagetitle']);

        return $row === null ? null : ['id' => (int) $row->id, 'title' => (string) $row->pagetitle, 'url' => $this->url((int) $row->id)];
    }

    public function buildingPageCache(): bool
    {
        return $this->buildingPageCache;
    }

    public function disableConditional(): void
    {
        $this->conditionalDisabled = true;
    }

    public function logWarning(string $message): void
    {
        $this->warnings[] = $message;
    }

    public string $requestUri = '/account/';


    public function routeUrl(string $path): string
    {
        return '/' . ltrim($path, '/');
    }

    public function requestUri(): string
    {
        return $this->requestUri;
    }

    public function csrfToken(): string
    {
        if (!isset($_SESSION) || !is_array($_SESSION)) {
            return '';
        }

        return Elcreator\aPaywall\Http\FormToken::issue($_SESSION);
    }
}
