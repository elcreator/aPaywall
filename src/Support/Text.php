<?php

namespace Elcreator\aPaywall\Support;

/** Translated messages of the package, escaped for HTML when asked. */
final class Text
{
    public const NAMESPACE = 'aPaywall';

    /** @param array<string, scalar> $replace */
    public static function get(string $key, array $replace = []): string
    {
        $full = self::NAMESPACE . '::global.' . $key;
        $text = function_exists('__') ? (string) __($full, $replace) : $full;

        if ($text !== $full) {
            return $text;
        }

        // No translator (CLI before boot): fall back to the English source.
        static $english = null;
        $english ??= require dirname(__DIR__, 2) . '/lang/en/global.php';
        $text = (string) ($english[$key] ?? $key);

        foreach ($replace as $name => $value) {
            $text = str_replace(':' . $name, (string) $value, $text);
        }

        return $text;
    }

    /** @param array<string, scalar> $replace */
    public static function html(string $key, array $replace = []): string
    {
        return self::e(self::get($key, $replace));
    }

    public static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
