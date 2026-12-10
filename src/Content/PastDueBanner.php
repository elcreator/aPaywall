<?php

namespace Elcreator\aPaywall\Content;

use Elcreator\aPaywall\Cache\CachePolicy;
use Elcreator\aPaywall\Levels\Levels;
use Elcreator\aPaywall\Subscriptions\LevelGrants;
use Elcreator\aPaywall\Support\Site;
use Elcreator\aPaywall\Support\Text;

/**
 * `[!aPaywallPastDue!]`: a notice for a member whose renewal failed and whose level is kept only by
 * the grace window, with the end of that access and a link to `subscriptions.billing_page`. Per
 * reader, so uncached only: a call whose output could land in the page cache renders nothing.
 */
final class PastDueBanner
{
    public function __construct(
        private readonly LevelGrants $grants,
        private readonly Levels $levels,
        private readonly Site $site,
        private readonly CachePolicy $cache,
        private readonly string $billingPage,
    ) {
    }

    public function render(): string
    {
        if ($this->site->buildingPageCache()) {
            $this->site->logWarning('aPaywall: [[aPaywallPastDue]] was called cached; call it uncached as [!aPaywallPastDue!].');

            return '';
        }

        $this->cache->markLevelDependent();
        $userId = $this->site->userId();
        $source = $userId > 0 ? $this->grants->pastDue($userId) : null;

        if ($source === null || !$this->levels->has((string) $source['level'])) {
            return '';
        }

        $label = $this->levels->get((string) $source['level'])->label;
        $until = $source['access_until'] === null ? null : substr((string) $source['access_until'], 0, 10);
        $html = '<p class="paywall-past-due-text">' . ($until === null
            ? Text::html('past_due_banner_open', ['level' => $label])
            : Text::html('past_due_banner', ['level' => $label, 'date' => $until])) . '</p>';
        $url = $this->billingPage === '' ? '' : $this->site->url($this->billingPage);

        if ($url !== '') {
            $html .= '<a class="paywall-past-due-action" href="' . Text::e($url) . '">' . Text::html('past_due_action') . '</a>';
        }

        return '<div class="paywall-past-due" role="status">' . $html . '</div>';
    }
}
