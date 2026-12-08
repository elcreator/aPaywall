<?php

/**
 * aPaywall configuration, merged under `cms.settings.aPaywall`.
 *
 * Override any key from `core/custom/config/cms/settings/aPaywall.php`.
 */
return [
    /*
     * Access levels, in any number and with any codes. Ordered by `rank` (unique integers); the
     * lowest is everyone's: visitors and readers without a level group. Every higher level is
     * granted by an EVO user group (`group`, or a list in `groups`); the highest level a reader's
     * groups grant wins. Codes are what the access level TV stores and what snippet parameters
     * name. `php artisan apaywall:check` validates this list against the EVO groups.
     *
     * The three levels below are an example; replace them with your own.
     */
    'levels' => [
        ['code' => 'free', 'label' => 'Free', 'rank' => 0],
        ['code' => 'silver', 'label' => 'Silver', 'rank' => 10, 'group' => 'Silver members'],
        ['code' => 'gold', 'label' => 'Gold', 'rank' => 20, 'group' => 'Gold members'],
    ],

    // Name of the TV holding a document's level code (`php artisan apaywall:tv` creates it from `levels`).
    'tv' => 'access_level',

    // What a reader without the level sees of the text: `paragraphs` (the first N <p>), `introtext` or `none`.
    'teaser' => [
        'mode' => 'paragraphs',
        'paragraphs' => 2,
    ],

    // A chunk replacing the built-in upgrade block. Placeholders: [+level+], [+label+], [+title+], [+text+],
    // [+upgrade+], [+signin+], [+pricing_url+], [+login_url+], [+return_url+], [+guest+] (1 or 0).
    'upsell' => [
        'chunk' => '',
    ],

    // Document ids or site-relative paths. `return_param` names the query parameter of the sign-in link
    // that carries the URL of the locked page.
    'pages' => [
        'pricing' => env('APAYWALL_PRICING_PAGE', ''),
        'login' => env('APAYWALL_LOGIN_PAGE', ''),
        'return_param' => 'refurl',
    ],

    'ads' => [
        // The level from which no ads are shown; null = the level right above the lowest (any paid level).
        'hide_from' => null,
        // Slot name => a chunk (`chunk`, placeholders [+slot+], [+href+], [+image+], [+alt+], [+text+]), or a
        // local picture (`image`, `width`, `height`, `alt`) or `text`, linking to `href` (default: the pricing page).
        // Links and pictures must be on the site: anything with a scheme or another host is dropped.
        'slots' => [
            'top' => ['text' => 'Read without ads on any paid level'],
            'inline' => ['text' => 'Read without ads on any paid level'],
            'sidebar' => ['text' => 'Read without ads on any paid level'],
        ],
    ],

    'cache' => [
        // Cache-Control: private, no-cache, must-revalidate, max-age=0 and Vary: Cookie on every level-dependent response.
        'headers' => true,
        // With cache_type = 2, add the reader's sign-in state, level and document groups (hashed) to the page cache key.
        'page_key' => true,
    ],
];
