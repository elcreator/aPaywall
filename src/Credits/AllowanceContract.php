<?php

namespace Elcreator\aPaywall\Credits;

/**
 * Contract v1 of `AllowanceGranted`, the event a subscriptions package (R01) publishes through
 * the aFina outbox when a paid period comes with an allowance, e.g. download credits.
 *
 * Envelope: event type `AllowanceGranted`, schema version 1, entity type `subscription`.
 * Payload members:
 *
 * - `allowance_id`   string, 1-128 chars, required: one grant; a repeat with the same id adds nothing.
 *                    Derive it from the paid invoice, e.g. `<invoice id>:downloads`;
 * - `environment`    `live` or `test`, required;
 * - `local_user_id`  the web user id as a string of digits, required;
 * - `allowance`      the allowance kind, e.g. `downloads`, required;
 * - `quantity`       integer 1-1000, required;
 * - `period_start`, `period_end`  RFC 3339 times with an offset, required; the end is after the start.
 *                    Unused units lapse at `period_end`;
 * - `subscription_id`, `plan_ref`  strings, optional, for the record.
 *
 * Consumers install MINIMISATION for their consumer id: the observe view of aFina keeps none of
 * these members by default.
 */
final class AllowanceContract
{
    public const TYPE = 'AllowanceGranted';
    public const VERSION = 1;
    public const ENTITY = 'subscription';
    public const MAX_QUANTITY = 1000;

    /** The payload members the consumer needs, nothing else (LB-EU-GDPR-MINIMISATION). */
    public const MINIMISATION = [
        'mode' => 'allowlist',
        'allow' => ['/allowance_id', '/environment', '/local_user_id', '/allowance', '/quantity', '/period_start', '/period_end',
        // AllowanceRevoked: the amounts and the revision, not the manager or the reason.
        '/revoke', '/proposed', '/revision'],
        'mask' => [],
    ];

    /**
     * Every problem of a payload, by member.
     *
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

        $quantity = $payload['quantity'] ?? null;

        if (!is_int($quantity) || $quantity < 1 || $quantity > self::MAX_QUANTITY) {
            $errors['/quantity'] = 'must be an integer from 1 to ' . self::MAX_QUANTITY;
        }

        $start = self::time($payload['period_start'] ?? null);
        $end = self::time($payload['period_end'] ?? null);

        if ($start === null) {
            $errors['/period_start'] = 'must be an RFC 3339 time with an offset';
        }

        if ($end === null) {
            $errors['/period_end'] = 'must be an RFC 3339 time with an offset';
        } elseif ($start !== null && $end <= $start) {
            $errors['/period_end'] = 'must be after period_start';
        }

        return $errors;
    }

    /** The grant of a valid payload. */
    public static function grant(array $payload): CreditGrant
    {
        return new CreditGrant(
            (string) $payload['allowance_id'],
            (int) $payload['local_user_id'],
            (string) $payload['environment'],
            (int) $payload['quantity'],
            self::time($payload['period_start']),
            self::time($payload['period_end']),
        );
    }

    private static function time(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/D', $value)) {
            return null;
        }

        try {
            return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }
}
