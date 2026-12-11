<?php

/**
 * aPaywall configuration, merged under `cms.settings.aPaywall`.
 *
 * Override any key from `core/custom/config/cms/settings/aPaywall.php`.
 */
return [
    // Off: the access gate stays closed as for a visitor who has not paid, and payments that arrive as events still
    // grant access. Nothing sells or manages: no checkout hooks, credit route, buy snippets, ads, MCP tools, commands.
    'enabled' => (bool) env('APAYWALL_ENABLED', true),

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

    /*
     * One-off products a paid order grants, by SKU (the shop line's SKU or its product SKU, any case):
     *   label   shown in the downloads list;
     *   files   file key => path in the download store (keys: letters, digits, `.`, `_`, `-`);
     *   group   an EVO user group the buyer joins, e.g. the group that reads one course's lessons;
     *           never a level group;
     *   credit  true: a download credit can be exchanged for it ("Get with credit");
     *   level   readers at this level or above download it without buying (null: only buyers).
     * `php artisan apaywall:check` validates this list. The entry below is an example; replace it.
     */
    'products' => [
        // 'PACK-EXAMPLE' => ['label' => 'Example pack', 'files' => ['zip' => 'packs/example.zip'], 'credit' => true],
    ],

    // Which shop orders grant products, as aFina reports them.
    'orders' => [
        // The aFina commerce source whose order ids the consumer reads.
        'source' => 'scommerce',
        // aFina environments with a consumer; add `test` for test checkouts. Only rights and credits of these
        // environments count: a test payment on a live-only site gives nothing.
        'environments' => ['live'],
        // Order payment statuses that mean paid in full (sCommerce: 3 paid).
        'paid_statuses' => [3],
        // Payment statuses that take the rights back (sCommerce: 6 refunded, 7 partially refunded).
        'revoke_payment_statuses' => [6, 7],
        // Order statuses that take the rights back (sCommerce: 0 deleted, 9 cancelled, 12 returned, 13 failed).
        'revoke_statuses' => [0, 9, 12, 13],
        // Whether a disputed payment (chargeback) takes the rights back at once. Off: they stay until a refund or
        // cancellation; a revoke is final, so a won dispute could not bring them back.
        'revoke_on_chargeback' => false,
        // Payment statuses of a dispute (sCommerce: 8 disputed).
        'dispute_payment_statuses' => [8],
    ],

    'downloads' => [
        // Directory outside the web root; null = core/storage/app/paywall.
        'root' => null,
        // A Laravel filesystem disk (config/filesystems.php) instead of the directory, e.g. S3; null = the directory.
        // For any other store, e.g. an aMount mount, bind your own Elcreator\aPaywall\Downloads\FileStore.
        'disk' => null,
        // How long a download link is valid.
        'link_minutes' => 30,
        // 32 random bytes, base64 or hex, that sign download links; empty = a key generated once and kept in the database.
        'key' => env('APAYWALL_DOWNLOAD_KEY', ''),
    ],

    'credits' => [
        // The allowance kind of AllowanceGranted events that counts as download credits.
        'allowance' => 'downloads',
    ],

    /*
     * Levels from a subscriptions package (MembershipLevelChanged, e.g. aFinaSubscriptions), one consumer per
     * environment in `orders.environments`. A published level without an entry here gives the level of the same
     * code; a code that names no level above is refused (the delivery fails until it is mapped).
     */
    'subscriptions' => [
        // The aFina source of the events taken; others are skipped (their revisions are another sequence).
        'source' => 'afinasubscriptions',
        // published level code => level code.
        'from_levels' => [],
        // plan code => level code; wins over from_levels, so a plan switch within a level changes the rights.
        'from_plans' => [],
        // Where a member whose renewal failed updates the payment method (document id or site path), linked from
        // [!aPaywallPastDue!]; empty: no link.
        'billing_page' => env('APAYWALL_BILLING_PAGE', ''),
    ],

    // Read-only tools for AI agents (paywall.level, paywall.health) when eMCP and aFina are installed; they need
    // aFina's afina_view permission.
    'mcp' => [
        'enabled' => true,
        // The eMCP server the tools join.
        'server' => 'content',
    ],

    // The right of withdrawal waiver for digital content in a one-off purchase (LB-EU-DIGITAL-WAIVER,
    // LB-SK-DIGITAL-WAIVER in docs/legal-basis.md).
    'withdrawal' => [
        // The statutory withdrawal period named in the checkbox text (LB-EU-WITHDRAWAL-14, LB-SK-WITHDRAWAL-14).
        'period_days' => 14,
        // Raise it whenever the checkbox text changes; it is stored with every consent
        // (LB-EU-WAIVER-CONFIRMATION, LB-SK-WAIVER-CONFIRMATION).
        'text_version' => '1',
        // The checkout field of the checkbox.
        'field' => 'paywall_withdrawal_waiver',
    ],
];
