<?php

namespace Elcreator\aPaywall\Content;

use Elcreator\aPaywall\Support\Text;

/** The part of a locked text that may be shown. Never more than asked for. */
final class Teaser
{
    public const MODE_PARAGRAPHS = 'paragraphs';
    public const MODE_INTROTEXT = 'introtext';
    public const MODE_NONE = 'none';

    /** Characters of plain text shown when the content has no paragraphs to cut at. */
    public const PLAIN_LIMIT = 280;

    public static function make(string $mode, string $content, string $introtext, int $paragraphs): string
    {
        return match ($mode) {
            self::MODE_INTROTEXT => self::introtext($introtext),
            self::MODE_NONE => '',
            default => self::paragraphs($content, $paragraphs),
        };
    }

    /** The first `$count` `<p>` elements; without any, the start of the plain text. */
    public static function paragraphs(string $html, int $count): string
    {
        if ($count <= 0 || trim($html) === '') {
            return '';
        }

        if (preg_match_all('~<p\b[^>]*>.*?</p>~is', $html, $matches) && $matches[0] !== []) {
            return implode("\n", array_slice($matches[0], 0, $count));
        }

        $plain = trim((string) preg_replace('/\s+/u', ' ', strip_tags($html)));

        if ($plain === '') {
            return '';
        }

        if (mb_strlen($plain) > self::PLAIN_LIMIT) {
            $cut = mb_substr($plain, 0, self::PLAIN_LIMIT);
            $space = mb_strrpos($cut, ' ');
            $plain = rtrim($space > 0 ? mb_substr($cut, 0, $space) : $cut, " ,.;:") . '…';
        }

        return '<p>' . Text::e($plain) . '</p>';
    }

    /** The summary field: as HTML when it holds markup, otherwise escaped into a paragraph. */
    public static function introtext(string $introtext): string
    {
        $introtext = trim($introtext);

        if ($introtext === '') {
            return '';
        }

        return str_contains($introtext, '<') ? $introtext : '<p>' . nl2br(Text::e($introtext), false) . '</p>';
    }
}
