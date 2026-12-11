<?php

namespace Elcreator\aPaywall\Subscriptions;

/**
 * Contract v1 of `MembershipLevelChanged`, the event a subscriptions package (aFinaSubscriptions R01)
 * publishes through the aFina outbox when a member's level or payment flag changes. The payload is
 * the resulting state, not a delta.
 *
 * Envelope: event type `MembershipLevelChanged`, schema version 1, entity type `member`, entity id
 * `<environment>:<user id>`. Payload members:
 *
 * - `local_user_id`  the web user id as digits, required;
 * - `environment`    `live` or `test`, required;
 * - `level`          the highest level the member's subscriptions give; absent when none does;
 * - `previous_level` the level before, optional;
 * - `past_due`       boolean, required: the access is kept only by the grace window;
 * - `reason`         one of REASONS, required;
 * - `revision`       integer from 1, per member, required: a higher one is newer;
 * - `changed_at`     RFC 3339 time, required;
 * - `subscription_id`, `plan_code`, `access_until` optional.
 */
final class MembershipContract
{
    public const TYPE = 'MembershipLevelChanged';
    public const VERSION = 1;
    public const ENTITY = 'member';
    public const SOURCE = 'afinasubscriptions';

    public const REASONS = ['subscribed', 'upgraded', 'downgraded', 'past_due', 'recovered', 'ended', 'grace_expired', 'plan_changed'];

    /** Producer level and plan codes. */
    public const CODE = '/^[a-z0-9][a-z0-9_.-]{0,63}$/D';

    /** The payload members the consumer needs, nothing else (LB-EU-GDPR-MINIMISATION). */
    public const MINIMISATION = [
        'mode' => 'allowlist',
        'allow' => ['/local_user_id', '/environment', '/level', '/past_due', '/reason', '/revision', '/changed_at',
            '/subscription_id', '/plan_code', '/access_until'],
        'mask' => [],
    ];

    /**
     * Every problem of a payload, by member. Unknown members are ignored: a minor version may add some.
     *
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    public static function errors(array $payload): array
    {
        $errors = [];
        $user = $payload['local_user_id'] ?? null;

        if (!is_string($user) || !ctype_digit($user) || (int) $user <= 0 || strlen($user) > 10) {
            $errors['/local_user_id'] = 'must be a positive user id as a string of digits';
        }

        if (!in_array($payload['environment'] ?? null, ['live', 'test'], true)) {
            $errors['/environment'] = 'must be live or test';
        }

        foreach (['level', 'previous_level', 'plan_code'] as $member) {
            if (array_key_exists($member, $payload) && (!is_string($payload[$member]) || !preg_match(self::CODE, $payload[$member]))) {
                $errors['/' . $member] = 'must be a lowercase code';
            }
        }

        if (!is_bool($payload['past_due'] ?? null)) {
            $errors['/past_due'] = 'must be a boolean';
        }

        if (!in_array($payload['reason'] ?? null, self::REASONS, true)) {
            $errors['/reason'] = 'must be one of ' . implode(', ', self::REASONS);
        }

        $revision = $payload['revision'] ?? null;

        if (!is_int($revision) || $revision < 1) {
            $errors['/revision'] = 'must be a positive integer';
        }

        if (self::time($payload['changed_at'] ?? null) === null) {
            $errors['/changed_at'] = 'must be an RFC 3339 time with an offset';
        }

        if (array_key_exists('access_until', $payload) && self::time($payload['access_until']) === null) {
            $errors['/access_until'] = 'must be an RFC 3339 time with an offset';
        }

        if (array_key_exists('subscription_id', $payload) && (!is_string($payload['subscription_id']) || $payload['subscription_id'] === '' || strlen($payload['subscription_id']) > 64)) {
            $errors['/subscription_id'] = 'must be a string of 1-64 characters';
        }

        return $errors;
    }

    /** The change of a valid payload. */
    public static function change(array $payload): MembershipChange
    {
        return new MembershipChange(
            (int) $payload['local_user_id'],
            (string) $payload['environment'],
            isset($payload['level']) ? (string) $payload['level'] : null,
            isset($payload['plan_code']) ? (string) $payload['plan_code'] : null,
            (bool) $payload['past_due'],
            (string) $payload['reason'],
            (int) $payload['revision'],
            self::time($payload['changed_at']),
            isset($payload['access_until']) ? self::time($payload['access_until']) : null,
            (string) ($payload['subscription_id'] ?? ''),
        );
    }

    public static function time(mixed $value): ?\DateTimeImmutable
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
