<?php

namespace Elcreator\aPaywall\Http;

use Elcreator\aPaywall\Access\SessionRefresher;
use Elcreator\aPaywall\Credits\Credits;
use Elcreator\aPaywall\Support\LocalUrl;
use Elcreator\aPaywall\Support\Site;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * `POST paywall/credit` ("Get with credit"): spends one credit on `sku` for the signed-in user and
 * returns to the site path in `return` with `paywall_credit=<result>`. The form's `_token` must
 * match the session's FormToken: the core verifies CSRF tokens for manager sessions only.
 */
final class CreditController
{
    public const RESULT_PARAM = 'paywall_credit';
    public const EXPIRED = 'expired';
    public const UNAVAILABLE = 'unavailable';

    public function __construct(
        private readonly Credits $credits,
        private readonly SessionRefresher $refresher,
        private readonly Site $site,
    ) {
    }

    /** @param array<string, mixed> $input the request body */
    public function __invoke(array $input): Response
    {
        $session = isset($_SESSION) && is_array($_SESSION) ? $_SESSION : [];

        if (!FormToken::valid($session, $input['_token'] ?? null)) {
            $result = self::EXPIRED;
        } else {
            try {
                $this->refresher->refresh($_SESSION);
                $sku = is_string($input['sku'] ?? null) ? $input['sku'] : '';
                $result = $this->credits->spend($this->site->userId(), $sku);
            } catch (\Throwable $e) {
                $this->site->logWarning('aPaywall: a credit could not be spent: ' . $e->getMessage());
                $result = self::UNAVAILABLE;
            }
        }

        return new RedirectResponse(self::back((string) ($input['return'] ?? ''), $result), 303, [
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    private static function back(string $return, string $result): string
    {
        $path = LocalUrl::path($return);
        $path = str_starts_with($path, '/') ? (string) preg_replace('/#.*$/s', '', $path) : '/';
        $path = (string) preg_replace('/([?&])' . self::RESULT_PARAM . '=[^&]*&?/', '$1', $path);

        return rtrim($path, '?&') . (str_contains(rtrim($path, '?&'), '?') ? '&' : '?') . self::RESULT_PARAM . '=' . rawurlencode($result);
    }
}
