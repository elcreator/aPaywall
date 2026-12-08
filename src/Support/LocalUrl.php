<?php

namespace Elcreator\aPaywall\Support;

/** Keeps links and pictures on the site itself: no scheme, no other host. */
final class LocalUrl
{
    /** A site-relative path (`/pricing/`, `assets/ads/top.svg`) as it is, anything else as ''. */
    public static function path(string $url): string
    {
        $url = trim($url);

        if ($url === '' || str_starts_with($url, '//') || str_contains($url, '\\') || preg_match('/[\x00-\x20]/', $url)) {
            return '';
        }

        // A scheme (http:, javascript:, data:) before the first slash, query or fragment.
        if (preg_match('~^[^/?#]*:~', $url)) {
            return '';
        }

        return $url;
    }
}
