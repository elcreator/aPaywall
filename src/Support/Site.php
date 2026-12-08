<?php

namespace Elcreator\aPaywall\Support;

/** What aPaywall needs from the running CMS. EvoSite is the real one; tests use a fake. */
interface Site
{
    /** The signed-in web user, 0 for a visitor. */
    public function userId(): int;

    /** @return array<string, mixed> the document being rendered */
    public function document(): array;

    public function config(string $key, mixed $default = null): mixed;

    /** A chunk's source, or null when there is no such chunk. */
    public function chunk(string $name): ?string;

    /** @param array<string, scalar> $placeholders */
    public function parse(string $template, array $placeholders): string;

    /**
     * A document id as its URL, or a site-relative path as it is. Anything that could point to
     * another host gives an empty string.
     *
     * @param array<string, scalar> $query
     */
    public function url(int|string $target, array $query = []): string;

    /** @return array{id: int, title: string, url: string}|null a published, not deleted document */
    public function publishedDocument(int $id): ?array;

    /** True on a cacheable page unless the call is provably the uncached ([!...!]) pass, whose output is never cached. */
    public function buildingPageCache(): bool;

    /** Stops the core from answering 304 from its Last-Modified/ETag for this response. */
    public function disableConditional(): void;

    public function logWarning(string $message): void;

    /** A path of the package's routes (`paywall/download/...`) under the site's base URL. */
    public function routeUrl(string $path): string;

    /** The path and query of the current request. */
    public function requestUri(): string;

    /** The session's token for forms posting to the package's routes (Http\FormToken); '' without a session. */
    public function csrfToken(): string;
}
