<?php

use Elcreator\aPaywall\Content\ContentGate;
use Elcreator\aPaywall\Content\Teaser;
use Elcreator\aPaywall\Levels\Levels;

function pwGate(): ContentGate
{
    return app(ContentGate::class);
}

it('gives a reader without the level the teaser and the upsell, never the full text', function (array $config) {
    pwBoot($config, ['pages' => ['pricing' => '/plans/', 'login' => '/sign-in/']]);
    $codes = pwCodes($config);
    $levels = Levels::fromConfig($config);
    $doc = pwDocument('Long read', pwArticle(), end($codes));
    PwState::$site->document = pwDocumentObject($doc);

    foreach (array_slice($codes, 0, -1) as $code) {
        PwState::$site->userId = $code === $codes[0] ? 0 : pwUserAt($config, $code);
        $html = pwGate()->render();

        expect($html)->not->toContain('SECRET-BODY-MARKER')
            ->toContain('First paragraph')->toContain('Second paragraph')
            ->toContain('class="paywall-upsell" data-paywall-level="' . end($codes) . '"')
            ->toContain('href="/plans/">Upgrade to ' . $levels->highest()->label . '</a>');
    }

    expect(PwState::$headers)->toContain('Vary: Cookie');
})->with(pwLevelSets());

it('gives a reader with the level the whole text', function (array $config) {
    pwBoot($config);
    $codes = pwCodes($config);
    $doc = pwDocument('Long read', pwArticle(), $codes[1]);
    PwState::$site->document = pwDocumentObject($doc);

    foreach (array_slice($codes, 1) as $code) {
        app(Elcreator\aPaywall\Paywall::class)->forget();
        PwState::$site->userId = pwUserAt($config, $code);
        expect(pwGate()->render())->toBe(pwArticle());
    }
})->with(pwLevelSets());

it('opens a document without the TV or with the lowest level to everyone', function (array $config) {
    pwBoot($config);
    PwState::$site->document = pwDocumentObject(pwDocument('Open', pwArticle()));
    expect(pwGate()->render())->toBe(pwArticle());

    PwState::$site->document = pwDocumentObject(pwDocument('Lowest', pwArticle(), pwCodes($config)[0]));
    expect(pwGate()->render())->toBe(pwArticle());
})->with(pwLevelSets());

it('locks a document with an unknown level for all but the highest level', function (array $config) {
    pwBoot($config);
    $codes = pwCodes($config);
    PwState::$site->document = pwDocumentObject(pwDocument('Typo', pwArticle(), 'no-such-level'));

    PwState::$site->userId = pwUserAt($config, $codes[count($codes) - 2]);
    expect(pwGate()->render())->not->toContain('SECRET-BODY-MARKER');

    app(Elcreator\aPaywall\Paywall::class)->forget();
    PwState::$site->userId = pwUserAt($config, end($codes));
    expect(pwGate()->render())->toBe(pwArticle());
})->with(pwLevelSets());

it('takes the level from a plain TV value and from the level parameter', function (array $config) {
    pwBoot($config);
    $codes = pwCodes($config);
    PwState::$site->document = ['id' => 3, 'content' => pwArticle(), 'introtext' => '', 'access_level' => end($codes)];
    expect(pwGate()->render())->not->toContain('SECRET-BODY-MARKER');

    PwState::$site->document = ['id' => 3, 'content' => pwArticle(), 'introtext' => ''];
    expect(pwGate()->render(['level' => end($codes)]))->not->toContain('SECRET-BODY-MARKER')
        ->and(pwGate()->render())->toBe(pwArticle());
})->with(pwLevelSets());

it('offers a visitor a sign-in link back to the page, and a member none', function (array $config) {
    pwBoot($config, ['pages' => ['pricing' => 5, 'login' => '/sign-in/', 'return_param' => 'back']]);
    $codes = pwCodes($config);
    $doc = pwDocument('Long read', pwArticle(), end($codes));
    PwState::$site->document = pwDocumentObject($doc);

    expect(pwGate()->render())
        ->toContain('href="/doc-5/">Upgrade to')
        ->toContain('class="paywall-upsell__signin" href="/sign-in/?back=%2Fdoc-' . $doc . '%2F">Already a member? Sign in</a>');

    PwState::$site->userId = pwUserAt($config, $codes[0]);
    expect(pwGate()->render())->not->toContain('paywall-upsell__signin');
})->with(pwLevelSets());

it('shows the introtext or nothing as the teaser when asked', function (array $config) {
    pwBoot($config, ['teaser' => ['mode' => 'introtext']]);
    $doc = pwDocument('Long read', pwArticle(), Levels::fromConfig($config)->highest()->code);
    PwState::$site->document = pwDocumentObject($doc);

    expect(pwGate()->render())->toContain('<div class="paywall-teaser"><p>Intro of Long read</p></div>')
        ->not->toContain('First paragraph');
    expect(pwGate()->render(['teaser' => 'none']))->toStartWith('<div class="paywall-upsell"');
    expect(pwGate()->render(['teaser' => 'paragraphs', 'paragraphs' => 1]))->toContain('First paragraph')->not->toContain('Second paragraph');
})->with(pwLevelSets());

it('renders the upsell through a chunk with escaped placeholders', function (array $config) {
    pwBoot($config, ['upsell' => ['chunk' => 'myUpsell'], 'pages' => ['pricing' => '/plans/']]);
    PwState::$site->chunks['myUpsell'] = '<b>[+label+]|[+level+]|[+pricing_url+]|[+guest+]|[+upgrade+]</b>';
    $levels = Levels::fromConfig($config);
    PwState::$site->document = pwDocumentObject(pwDocument('Long read', pwArticle(), $levels->highest()->code));

    expect(pwGate()->render(['teaser' => 'none']))
        ->toBe('<b>' . $levels->highest()->label . '|' . $levels->highest()->code . '|/plans/|1|Upgrade to ' . $levels->highest()->label . '</b>');
})->with(pwLevelSets());

it('never stores a reader\'s full text in the page cache from a cached call', function (array $config) {
    pwBoot($config);
    $codes = pwCodes($config);
    PwState::$site->document = pwDocumentObject(pwDocument('Long read', pwArticle(), end($codes)));
    PwState::$site->userId = pwUserAt($config, end($codes));
    PwState::$site->buildingPageCache = true;

    expect(pwGate()->render())->not->toContain('SECRET-BODY-MARKER')
        ->and(PwState::$site->warnings[0])->toContain('[!aPaywallContent!]');
})->with(pwLevelSets());

it('refuses a cached call even when the page cache is kept per level', function () {
    $config = pwLevelSets()['two levels'][0];
    pwBoot($config, ['pages' => ['login' => '/sign-in/']]);
    PwState::$site->config['cache_type'] = 2;
    PwState::$site->document = pwDocumentObject(pwDocument('Long read', pwArticle(), 'member'));
    PwState::$site->userId = pwUserAt($config, 'member');
    PwState::$site->buildingPageCache = true;

    // Teaser for everyone, and the same upgrade block whoever builds the cache (sign-in link included).
    expect(pwGate()->render())->not->toContain('SECRET-BODY-MARKER')->toContain('paywall-upsell__signin');
});

it('cuts teasers at paragraphs and never past the limit', function () {
    expect(Teaser::paragraphs(pwArticle(), 2))->toBe("<p>First paragraph, open to all.</p>\n<p>Second paragraph, still a teaser.</p>")
        ->and(Teaser::paragraphs(pwArticle(), 0))->toBe('')
        ->and(Teaser::paragraphs('<P class="x">One</P><p>Two</p>', 1))->toBe('<p class="x">One</p>')
        ->and(Teaser::paragraphs('<div>' . str_repeat('word ', 100) . '</div>', 2))->toStartWith('<p>word word')->toEndWith('…</p>')
        ->and(mb_strlen(strip_tags(Teaser::paragraphs(str_repeat('word ', 100), 1))))->toBeLessThanOrEqual(Teaser::PLAIN_LIMIT + 1)
        ->and(Teaser::introtext("Line <one>\nLine two"))->toBe("Line <one>\nLine two")
        ->and(Teaser::introtext("Line & one\nLine two"))->toBe("<p>Line &amp; one<br>\nLine two</p>")
        ->and(Teaser::introtext(''))->toBe('');
});

it('builds teasers from visible paragraphs only', function () {
    $html = '<!-- <p>COMMENTED-SECRET</p> -->'
        . '<script>var s = "<p>SCRIPT-SECRET</p>";</script>'
        . '<style>p::after { content: "STYLE-SECRET"; }</style>'
        . '<template><p>TEMPLATE-SECRET</p></template>'
        . '<div hidden><p>HIDDEN-SECRET</p></div>'
        . '<p aria-hidden="true">ARIA-SECRET</p>'
        . '<p>Первый абзац — «привет», naïve café 🙂.</p>'
        . '<p>Second &amp; visible.</p>'
        . '<p>Third.</p>';
    $teaser = Teaser::paragraphs($html, 2);

    expect($teaser)->toBe("<p>Первый абзац — «привет», naïve café 🙂.</p>\n<p>Second &amp; visible.</p>");

    foreach (['COMMENTED', 'SCRIPT', 'STYLE', 'TEMPLATE', 'HIDDEN', 'ARIA'] as $secret) {
        expect($teaser)->not->toContain($secret . '-SECRET');
    }

    // Without visible paragraphs the plain-text fallback skips the same parts.
    $plain = Teaser::paragraphs('<!-- <p>COMMENTED-SECRET</p> --><script>SCRIPT-SECRET</script><div>Žluťoučký kůň</div>', 1);

    expect($plain)->toBe('<p>Žluťoučký kůň</p>');
});
