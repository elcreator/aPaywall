<?php

namespace Elcreator\aPaywall\Content;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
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

    /** Elements whose content is never visible text. */
    private const INVISIBLE = ['script', 'style', 'template', 'noscript'];

    /**
     * The first `$count` visible `<p>` elements; without any, the start of the plain text. Comments,
     * scripts, styles, templates and anything inside a `hidden` or `aria-hidden="true"` element are
     * never part of it.
     */
    public static function paragraphs(string $html, int $count): string
    {
        if ($count <= 0 || trim($html) === '') {
            return '';
        }

        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);

        try {
            // The meta tag makes libxml read the fragment as UTF-8 instead of Latin-1.
            $doc->loadHTML(
                '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>',
                LIBXML_NONET | LIBXML_COMPACT,
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $body = $doc->getElementsByTagName('body')->item(0);

        if (!$body instanceof DOMElement) {
            return '';
        }

        $xpath = new DOMXPath($doc);
        $invisible = './/comment() | ' . implode(' | ', array_map(static fn (string $tag): string => './/' . $tag, self::INVISIBLE))
            . ' | .//*[@hidden] | .//*[translate(@aria-hidden, "TRUE", "true") = "true"]';

        foreach (iterator_to_array($xpath->query($invisible, $body) ?: []) as $node) {
            /** @var DOMNode $node */
            $node->parentNode?->removeChild($node);
        }

        $kept = [];

        foreach ($body->getElementsByTagName('p') as $paragraph) {
            $kept[] = (string) $doc->saveHTML($paragraph);

            if (count($kept) === $count) {
                break;
            }
        }

        if ($kept !== []) {
            return implode("\n", $kept);
        }

        $plain = trim((string) preg_replace('/\s+/u', ' ', $body->textContent));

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
