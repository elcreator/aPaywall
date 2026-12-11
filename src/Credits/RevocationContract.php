<?php

namespace Elcreator\aPaywall\Credits;

/**
 * Contract v1 of `AllowanceRevoked` (aFinaSubscriptions): after a refund a manager takes back part of a granted
 * allowance. Envelope: schema 1, entity type `subscription`. The members aPaywall reads:
 *
 * - `allowance_id`, `environment`, `local_user_id`, `allowance` as in AllowanceGranted;
 * - `revoke` (1-1000) the units to take back, `proposed` (0-1000) what the producer proposed;
 * - `revision` from 1 per `allowance_id`: each revision takes back `revoke` more, a repeat takes nothing.
 *
 * The producer does not know what was used: at most the unused credits are taken back.
 */
final class RevocationContract
{
    public const TYPE = 'AllowanceRevoked';
    public const VERSION = 1;

    /**
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    public static function errors(array $payload): array
    {
        $errors = [];
        $id = $payload['allowance_id'] ?? null;

        if (!is_string($id) || $id === '' || strlen($id) > 128) {
            $errors['/allowance_id'] = 'must be a string of 1-128 characters';
        }

        if (!in_array($payload['environment'] ?? null, ['live', 'test'], true)) {
            $errors['/environment'] = 'must be live or test';
        }

        $user = $payload['local_user_id'] ?? null;

        if (!is_string($user) || !ctype_digit($user) || (int) $user <= 0 || strlen($user) > 10) {
            $errors['/local_user_id'] = 'must be a positive user id as a string of digits';
        }

        if (!is_string($payload['allowance'] ?? null) || !preg_match('/^[a-z0-9][a-z0-9_.-]{0,63}$/D', $payload['allowance'])) {
            $errors['/allowance'] = 'must be a lowercase kind such as downloads';
        }

        foreach (['revoke' => 1, 'proposed' => 0] as $member => $min) {
            $value = $payload[$member] ?? null;

            if (!is_int($value) || $value < $min || $value > AllowanceContract::MAX_QUANTITY) {
                $errors['/' . $member] = 'must be an integer from ' . $min . ' to ' . AllowanceContract::MAX_QUANTITY;
            }
        }

        if (!is_int($payload['revision'] ?? null) || $payload['revision'] < 1) {
            $errors['/revision'] = 'must be a positive integer';
        }

        return $errors;
    }

    /** The revocation of a valid payload. */
    public static function revocation(array $payload): CreditRevocation
    {
        return new CreditRevocation(
            (string) $payload['allowance_id'],
            (int) $payload['local_user_id'],
            (string) $payload['environment'],
            (int) $payload['revision'],
            (int) $payload['revoke'],
            (int) $payload['proposed'],
        );
    }
}
