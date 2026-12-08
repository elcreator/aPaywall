<?php

/**
 * Snippet calls in the README and docs stay whole inside inline code.
 *
 * In `[!name? &key=`value`!]` the single backtick before "value" closes the
 * code span, so GitHub shows the value as plain text and drops the backticks.
 * Such a call needs a double-backtick span: `` [!name? &key=`value`!] ``.
 */

/** @return int[] lines with a one-backtick span that ends on "=" and is continued by a backticked value */
function pwBrokenSnippetSpans(string $markdown): array
{
    $hits = [];
    $fence = false;

    foreach (preg_split('/\R/', $markdown) as $i => $line) {
        if (preg_match('/^\s*(```|~~~)/', $line)) {
            $fence = !$fence;
            continue;
        }
        if ($fence) {
            continue;
        }

        // CommonMark: a span opened by n backticks closes at the next run of exactly n.
        preg_match_all('/`+/', $line, $m, PREG_OFFSET_CAPTURE);
        $runs = $m[0];
        $count = count($runs);
        for ($r = 0; $r < $count; $r++) {
            $n = strlen($runs[$r][0]);
            for ($c = $r + 1; $c < $count && strlen($runs[$c][0]) !== $n; $c++);
            if ($c === $count) {
                continue;
            }

            $start = $runs[$r][1] + $n;
            $body = substr($line, $start, $runs[$c][1] - $start);
            $after = substr($line, $runs[$c][1] + $n);
            if ($n === 1 && preg_match('/=\\\\?$/', $body) && preg_match('/^[^\s`|,.;:)][^`|]*`/', $after)) {
                $hits[] = $i + 1;
            }
            $r = $c;
        }
    }

    return $hits;
}

it('flags a snippet parameter cut out of inline code', function (string $line) {
    expect(pwBrokenSnippetSpans($line))->toBe([1]);
})->with([
    'table cell' => '| `[!aPaywallLock? &id=`[+id+]`!]` | a lock mark |',
    'bare parameter' => 'the level code (`&field=`label`` for its label)',
    'escaped backticks' => 'Snippet parameters: `[[name?&key=\`value\`]]`',
]);

it('accepts double-backtick spans and options that end on "="', function (string $line) {
    expect(pwBrokenSnippetSpans($line))->toBe([]);
})->with([
    'snippet' => '| `` [!aPaywallAds? &slot=`top` &hide_from=`plus`!] `` | a house ad |',
    'parameter' => 'the level code (`` &field=`label` `` for its label)',
    'cli option' => 'reports progress, `--cancel` stops it, `--id=` limits it to order ids.',
    'option list' => '`--tag=`, `--docs=en,ru`, `--source=`',
    'empty parameter' => 'all of which take `&return=` to come back to the page they sit on.',
    'fenced block' => "```\n`[!x? &a=`b`!]`\n```",
]);

it('keeps every snippet call of the README and docs inside code', function () {
    $files = array_merge([pwPath('README.md'), pwPath('CHANGELOG.md')], glob(pwPath('docs') . '/*.md') ?: []);
    $broken = [];

    foreach ($files as $file) {
        foreach (pwBrokenSnippetSpans((string) file_get_contents($file)) as $line) {
            $broken[] = basename($file) . ':' . $line;
        }
    }

    expect($broken)->toBe([]);
});
