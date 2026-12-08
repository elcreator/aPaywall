<?php

namespace Elcreator\aPaywall\Http;

/**
 * The CSRF token of the package's forms, kept in the web session. The core's VerifyCsrfToken
 * checks manager sessions only, so the credit form carries and checks its own token.
 */
final class FormToken
{
    public const SESSION_KEY = 'aPaywallFormToken';

    /** @param array<string, mixed> $session usually $_SESSION */
    public static function issue(array &$session): string
    {
        $token = $session[self::SESSION_KEY] ?? null;

        if (!is_string($token) || strlen($token) !== 64) {
            $token = $session[self::SESSION_KEY] = bin2hex(random_bytes(32));
        }

        return $token;
    }

    /** @param array<string, mixed> $session */
    public static function valid(array $session, mixed $token): bool
    {
        $expected = $session[self::SESSION_KEY] ?? null;

        return is_string($expected) && strlen($expected) === 64 && is_string($token) && hash_equals($expected, $token);
    }
}
