<?php

namespace Elcreator\aPaywall\Ads;

use Elcreator\aPaywall\Levels\Level;
use Elcreator\aPaywall\Paywall;
use Elcreator\aPaywall\Support\LocalUrl;
use Elcreator\aPaywall\Support\Site;
use Elcreator\aPaywall\Support\Text;

/**
 * `[!aPaywallAds? &slot=`top` &hide_from=`<level code>`!]`: a house ad for readers below
 * `hide_from`, nothing at all from that level on (no markup hidden with CSS).
 *
 * A slot is a chunk (`chunk`) or a picture and link from the configuration. Pictures and links
 * must be on the site: no scripts, trackers or requests to another host.
 */
final class AdSlots
{
    /** @param array<string, mixed> $config the `ads` configuration */
    public function __construct(
        private readonly Paywall $paywall,
        private readonly Site $site,
        private readonly array $config,
        private readonly string $defaultHref = '',
    ) {
    }

    /**
     * The level from which no ads are shown: `$code` when it is a level, otherwise `ads.hide_from`,
     * otherwise the level above the lowest. Null when nothing hides ads (a site with one level).
     */
    public function hiddenFrom(?string $code = null): ?Level
    {
        $levels = $this->paywall->levels();

        foreach ([$code, $this->config['hide_from'] ?? null] as $candidate) {
            $candidate = trim((string) $candidate);

            if ($candidate === '') {
                continue;
            }
            if ($levels->has($candidate)) {
                return $levels->get($candidate);
            }
            $this->site->logWarning('aPaywallAds: "' . $candidate . '" is not a level; using the default.');
        }

        return $levels->above($levels->lowest()->code);
    }

    public function seesAds(?string $hideFrom = null): bool
    {
        $from = $this->hiddenFrom($hideFrom);

        return $from === null || $this->paywall->levelOf()->rank < $from->rank;
    }

    public function render(string $slot, ?string $hideFrom = null): string
    {
        if (!$this->seesAds($hideFrom)) {
            return '';
        }

        $definition = ((array) ($this->config['slots'] ?? []))[$slot] ?? null;

        if (!is_array($definition)) {
            return '';
        }

        $href = $this->site->url($definition['href'] ?? $this->defaultHref);
        $image = LocalUrl::path((string) ($definition['image'] ?? ''));
        $alt = (string) ($definition['alt'] ?? '');
        $text = (string) ($definition['text'] ?? '');

        $chunk = $this->site->chunk((string) ($definition['chunk'] ?? ''));
        if ($chunk !== null) {
            return $this->site->parse($chunk, array_map(static fn ($v): string => Text::e((string) $v), [
                'slot' => $slot, 'href' => $href, 'image' => $image, 'alt' => $alt, 'text' => $text,
            ]));
        }

        if ($href === '' || ($image === '' && $text === '')) {
            return '';
        }

        $inner = $image !== ''
            ? '<img src="' . Text::e($image) . '" alt="' . Text::e($alt) . '"'
                . (isset($definition['width']) ? ' width="' . (int) $definition['width'] . '"' : '')
                . (isset($definition['height']) ? ' height="' . (int) $definition['height'] . '"' : '')
                . ' loading="lazy">'
            : Text::e($text);

        return '<aside class="paywall-ad paywall-ad--' . Text::e($slot) . '" data-ad-slot="' . Text::e($slot) . '">'
            . '<a href="' . Text::e($href) . '">' . $inner . '</a>'
            . '<small class="paywall-ad__label">' . Text::html('ad_label') . '</small></aside>';
    }
}
