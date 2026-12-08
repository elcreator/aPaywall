<?php

namespace Elcreator\aPaywall\Content;

use Elcreator\aPaywall\Levels\Level;
use Elcreator\aPaywall\Support\Site;
use Elcreator\aPaywall\Support\Text;

/**
 * The "upgrade" block: what level is needed, a link to the pricing page and, for a visitor, a
 * sign-in link that returns to the page. A chunk (`upsell.chunk`) replaces the built-in markup and
 * gets the same values as placeholders.
 */
final class Upsell
{
    /** @param array<string, mixed> $config the package configuration */
    public function __construct(private readonly Site $site, private readonly array $config)
    {
    }

    /** @param string $returnTo URL of the locked page, for the sign-in link */
    public function render(Level $need, bool $guest, string $returnTo, string $title = ''): string
    {
        $pages = (array) ($this->config['pages'] ?? []);
        $pricing = $this->site->url($pages['pricing'] ?? '');
        $param = (string) ($pages['return_param'] ?? 'refurl');
        $login = $guest ? $this->site->url($pages['login'] ?? '', $returnTo !== '' && $param !== '' ? [$param => $returnTo] : []) : '';

        $values = [
            'level' => $need->code,
            'label' => $need->label,
            'title' => $title,
            'guest' => $guest ? '1' : '0',
            'pricing_url' => $pricing,
            'login_url' => $login,
            'return_url' => $returnTo,
            'text' => $title !== '' ? Text::get('upsell_text_titled', ['title' => $title, 'level' => $need->label]) : Text::get('upsell_text', ['level' => $need->label]),
            'upgrade' => Text::get('upsell_upgrade', ['level' => $need->label]),
            'signin' => Text::get('upsell_signin'),
        ];

        $chunk = $this->site->chunk((string) ($this->config['upsell']['chunk'] ?? ''));

        if ($chunk !== null) {
            return $this->site->parse($chunk, array_map(static fn ($v): string => Text::e((string) $v), $values));
        }

        $html = '<div class="paywall-upsell" data-paywall-level="' . Text::e($need->code) . '">'
            . '<p class="paywall-upsell__text">' . Text::e($values['text']) . '</p>'
            . '<p class="paywall-upsell__actions">';

        if ($pricing !== '') {
            $html .= '<a class="paywall-upsell__upgrade" href="' . Text::e($pricing) . '">' . Text::e($values['upgrade']) . '</a>';
        }

        if ($login !== '') {
            $html .= ' <a class="paywall-upsell__signin" href="' . Text::e($login) . '">' . Text::e($values['signin']) . '</a>';
        }

        return $html . '</p></div>';
    }
}
