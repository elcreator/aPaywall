<?php

namespace Elcreator\aPaywall\Cache;

/**
 * Keeps a response that depends on the reader's level out of shared caches.
 *
 * Once anything level-dependent is rendered, the response gets `Cache-Control: private` (merged
 * into what is already set, so `no-store` from the session stays) and `Vary: Cookie`, and the core
 * is told not to answer 304. Headers are sent at once, because the core may exit with a 304 before
 * OnWebPagePrerender; apply() runs again there in case something replaced them in between.
 */
final class CachePolicy
{
    private bool $marked = false;

    /**
     * @param \Closure(string): void   $send     sends one header line, replacing one of the same name
     * @param \Closure(): list<string> $existing the header lines set so far (headers_list())
     * @param \Closure(): void         $onMark   called once, on the first mark
     */
    public function __construct(
        private readonly \Closure $send,
        private readonly \Closure $existing,
        private readonly \Closure $onMark,
        private readonly bool $enabled = true,
    ) {
    }

    public function markLevelDependent(): void
    {
        if (!$this->enabled) {
            return;
        }

        if (!$this->marked) {
            $this->marked = true;
            ($this->onMark)();
        }

        $this->apply();
    }

    public function isMarked(): bool
    {
        return $this->marked;
    }

    public function apply(): void
    {
        if (!$this->marked) {
            return;
        }

        foreach (self::headers(($this->existing)()) as $line) {
            ($this->send)($line);
        }
    }

    /**
     * The Cache-Control and Vary lines to send, given the lines already set.
     *
     * @param list<string> $existing
     * @return list<string>
     */
    public static function headers(array $existing): array
    {
        $cacheControl = null;
        $vary = null;

        foreach ($existing as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $name = strtolower(trim($name));

            if ($name === 'cache-control') {
                $cacheControl = trim($value);
            } elseif ($name === 'vary') {
                $vary = trim($value);
            }
        }

        $directives = [];
        foreach (explode(',', (string) $cacheControl) as $directive) {
            $directive = trim($directive);
            $key = strtolower(explode('=', $directive, 2)[0]);

            if ($directive === '' || in_array($key, ['public', 'private', 's-maxage', 'proxy-revalidate'], true)) {
                continue;
            }
            $directives[] = $directive;
        }

        if ($directives === []) {
            $directives[] = 'no-cache';
        }

        $varyList = array_values(array_filter(array_map('trim', explode(',', (string) $vary)), static fn ($v) => $v !== ''));

        if (!in_array('*', $varyList, true) && !in_array('cookie', array_map('strtolower', $varyList), true)) {
            $varyList[] = 'Cookie';
        }

        return [
            'Cache-Control: ' . implode(', ', ['private', ...$directives]),
            'Vary: ' . implode(', ', $varyList),
        ];
    }

    /** The core's page cache key with the reader's level, for sites that cache whole pages per level. */
    public static function pageCacheKey(string $hash, string $levelCode): string
    {
        return $hash . '_paywall-' . $levelCode;
    }
}
