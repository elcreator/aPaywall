<?php

namespace Elcreator\aPaywall\Content;

use Elcreator\aPaywall\Access\RequiredLevels;
use Elcreator\aPaywall\Paywall;
use Elcreator\aPaywall\Support\Site;

/**
 * `[!aPaywallContent!]`: the document's content for a reader with its level, otherwise a teaser and
 * the upsell block. The full text never reaches the HTML of a reader without the level.
 *
 * Parameters: `level` (a level code instead of the TV), `teaser` (`paragraphs`|`introtext`|`none`),
 * `paragraphs` (how many).
 */
final class ContentGate
{
    /** @param array<string, mixed> $config the package configuration */
    public function __construct(
        private readonly Paywall $paywall,
        private readonly RequiredLevels $required,
        private readonly Upsell $upsell,
        private readonly Site $site,
        private readonly array $config,
    ) {
    }

    /** @param array<string, mixed> $params */
    public function render(array $params = []): string
    {
        $levels = $this->paywall->levels();
        $document = $this->site->document();
        $level = trim((string) ($params['level'] ?? ''));
        $need = $level !== '' ? $levels->resolve($level) : $this->required->forDocumentObject($document);

        $reader = $this->paywall->levelOf();
        $guest = null;

        // Whatever runs outside the uncached pass on a cacheable page may be stored for every reader,
        // also with the level in the page cache key (another listener may replace the key): fail closed.
        if ($this->site->buildingPageCache()) {
            $this->site->logWarning('aPaywallContent must be called uncached: [!aPaywallContent!]. Showing the teaser to everyone.');
            $reader = $levels->lowest();
            $guest = true;
        }

        if ($levels->allows($reader->code, $need->code)) {
            return (string) ($document['content'] ?? '');
        }

        $teaserConfig = (array) ($this->config['teaser'] ?? []);
        $mode = (string) ($params['teaser'] ?? $teaserConfig['mode'] ?? Teaser::MODE_PARAGRAPHS);
        $count = (int) ($params['paragraphs'] ?? $teaserConfig['paragraphs'] ?? 2);

        $teaser = Teaser::make($mode, (string) ($document['content'] ?? ''), (string) ($document['introtext'] ?? ''), $count);
        $id = (int) ($document['id'] ?? 0);

        return ($teaser === '' ? '' : '<div class="paywall-teaser">' . $teaser . '</div>')
            . $this->upsell->render($need, $guest ?? $this->paywall->isGuest(), $id > 0 ? $this->site->url($id) : '');
    }
}
