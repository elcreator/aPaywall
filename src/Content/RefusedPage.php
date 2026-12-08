<?php

namespace Elcreator\aPaywall\Content;

use Elcreator\aPaywall\Access\RequiredLevels;
use Elcreator\aPaywall\Paywall;
use Elcreator\aPaywall\Support\Site;

/**
 * `[!aPaywallUpsell!]` on the `unauthorized_page`. The core forwards a refused private document
 * there with `$_REQUEST['refurl']` = its id; the block names that page and the level it needs.
 * The id may as well come from the query string, so only a published document's title and URL
 * are shown, never anything else of it, and nothing of a private document no level opens.
 */
final class RefusedPage
{
    public function __construct(
        private readonly Paywall $paywall,
        private readonly RequiredLevels $required,
        private readonly Upsell $upsell,
        private readonly Site $site,
    ) {
    }

    public function render(mixed $refurl): string
    {
        $levels = $this->paywall->levels();
        $reader = $this->paywall->levelOf();
        $id = is_scalar($refurl) && ctype_digit((string) $refurl) ? (int) $refurl : 0;
        $document = $this->site->publishedDocument($id);

        if ($document !== null && $this->required->openedByLevel($document['id'])) {
            $need = $this->required->forDocument($document['id']);

            return $this->upsell->render($need, $this->paywall->isGuest(), $document['url'], $document['title']);
        }

        // No page to name: offer the next level up.
        $need = $levels->above($reader->code) ?? $levels->highest();

        return $this->upsell->render($need, $this->paywall->isGuest(), '');
    }
}
