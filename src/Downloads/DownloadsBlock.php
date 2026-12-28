<?php

namespace Elcreator\aPaywall\Downloads;

use Elcreator\aPaywall\Cache\CachePolicy;
use Elcreator\aPaywall\Credits\Credits;
use Elcreator\aPaywall\Http\CreditController;
use Elcreator\aPaywall\Purchases\Catalog;
use Elcreator\aPaywall\Purchases\Rights;
use Elcreator\aPaywall\Support\Site;
use Elcreator\aPaywall\Support\Text;
use Elcreator\aPaywall\Support\Times;

/**
 * `[!aPaywallDownloads!]` for the account and thank-you pages: the reader's downloads with fresh
 * signed links; with `&order=<id>` only what that order granted; with `&credit=1` also the credit
 * balance and a "Get with credit" button per product a credit buys. Per reader, so uncached only:
 * a call whose output could land in the page cache renders nothing.
 */
final class DownloadsBlock
{
    public const ROUTE_CREDIT = 'paywall/credit';

    /** @param Catalog|\Closure(): Catalog $catalog */
    public function __construct(
        private readonly Downloads $downloads,
        private readonly Credits $credits,
        private Catalog|\Closure $catalog,
        private readonly Rights $rights,
        private readonly Site $site,
        private readonly CachePolicy $cache,
        private readonly string $orderSource,
    ) {
    }

    /** @param array<string, mixed> $params */
    public function render(array $params = []): string
    {
        if ($this->site->buildingPageCache()) {
            $this->site->logWarning('aPaywall: [[aPaywallDownloads]] was called cached; call it uncached as [!aPaywallDownloads!].');

            return '';
        }

        $this->cache->markLevelDependent();
        $userId = $this->site->userId();

        if ($userId <= 0) {
            return '';
        }

        $order = isset($params['order']) && ctype_digit((string) $params['order']) ? (string) $params['order'] : null;
        $entries = $this->downloads->entries($userId, $order === null ? null : $this->orderSource, $order);
        $html = $this->notice($_GET[CreditController::RESULT_PARAM] ?? null);

        if ($entries === []) {
            $html .= '<p class="paywall-downloads-empty">' . Text::html($order === null ? 'downloads_empty' : 'downloads_pending') . '</p>';
        } else {
            $html .= '<ul class="paywall-downloads-list">';

            foreach ($entries as $entry) {
                $links = array_map(static fn (array $file): string => '<a href="' . Text::e($file['url']) . '" rel="nofollow noopener" download>'
                    . Text::e($file['name']) . '</a>', $entry['files']);
                $html .= '<li class="paywall-download" data-sku="' . Text::e($entry['sku']) . '"><span class="paywall-download-label">'
                    . Text::e($entry['label']) . '</span> ' . implode(' ', $links) . '</li>';
            }

            $html .= '</ul>';
        }

        if ($order === null && in_array((string) ($params['credit'] ?? ''), ['1', 'true', 'yes'], true)) {
            $html .= $this->creditOffers($userId);
        }

        return '<div class="paywall-downloads">' . $html . '</div>';
    }

    private function creditOffers(int $userId): string
    {
        $balance = $this->credits->balance($userId);
        $expiry = $this->credits->nextExpiry($userId);
        $html = '<div class="paywall-credits" data-balance="' . $balance . '"><p class="paywall-credits-balance">'
            . Text::html('credits_balance', ['count' => $balance]);

        if ($expiry !== null) {
            $html .= ' ' . Text::html('credits_expiry', ['date' => $expiry->setTimezone(new \DateTimeZone(Times::zone()))->format('Y-m-d')]);
        }

        $html .= '</p>';

        if ($balance <= 0) {
            return $html . '</div>';
        }

        $catalog = $this->catalog instanceof \Closure ? ($this->catalog = ($this->catalog)()) : $this->catalog;
        $action = Text::e($this->site->routeUrl(self::ROUTE_CREDIT));
        $return = Text::e((string) preg_replace('/([?&])' . CreditController::RESULT_PARAM . '=[^&]*/', '$1', $this->site->requestUri()));
        $token = Text::e($this->site->csrfToken());
        $offers = '';

        foreach ($catalog->all() as $product) {
            if (!$product->credit || $this->rights->can($userId, $product)) {
                continue;
            }

            $offers .= '<li class="paywall-credit-offer" data-sku="' . Text::e($product->sku) . '"><span class="paywall-download-label">'
                . Text::e($product->label) . '</span> <form method="post" action="' . $action . '">'
                . '<input type="hidden" name="_token" value="' . $token . '">'
                . '<input type="hidden" name="sku" value="' . Text::e($product->sku) . '">'
                . '<input type="hidden" name="return" value="' . $return . '">'
                . '<button type="submit">' . Text::html('credits_get') . '</button></form></li>';
        }

        return $html . ($offers === '' ? '' : '<ul class="paywall-credit-offers">' . $offers . '</ul>') . '</div>';
    }

    private function notice(mixed $result): string
    {
        $known = [Credits::SPENT, Credits::NO_CREDITS, Credits::ALREADY_AVAILABLE, Credits::NOT_CREDITABLE, Credits::UNKNOWN, Credits::GUEST,
            CreditController::EXPIRED, CreditController::UNAVAILABLE];

        if (!is_string($result) || !in_array($result, $known, true)) {
            return '';
        }

        return '<p class="paywall-credits-notice" data-result="' . Text::e($result) . '">' . Text::html('credits_result_' . $result) . '</p>';
    }
}
