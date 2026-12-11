<?php

namespace Elcreator\aPaywall\Privacy;

use Elcreator\aFina\Privacy\SharedSubject;

/**
 * aPaywall's answer to `evo.SubjectData {action, subject: {email, user_id, external_ids}, dry_run}`,
 * which aFina's `afina:subject:*` commands fire: the user's rows as `{package, locations, found,
 * exported?, erased?}`, or null when there are none. Export and erase are answered only while the
 * owner switched on aFina's `privacy.shared_subject`.
 */
final class SubjectListener
{
    public const EVENT = 'evo.SubjectData';
    public const PACKAGE = 'aPaywall';

    /** @param \Closure(): SubjectData $data */
    public function __construct(private readonly \Closure $data)
    {
    }

    /** @return array{package: string, locations: list<string>, found: int, exported?: array<string, list<array<string, mixed>>>, erased?: int}|null */
    public function __invoke(mixed $payload = null): ?array
    {
        $action = is_array($payload) ? ($payload['action'] ?? null) : null;
        $subject = is_array($payload) && is_array($payload['subject'] ?? null) ? $payload['subject'] : [];
        $userId = self::userId($subject['user_id'] ?? null);

        if (!in_array($action, ['find', 'export', 'erase'], true) || $userId === null || ($action !== 'find' && !self::shared())) {
            return null;
        }

        $data = ($this->data)();
        $counts = $data->count($userId);

        if ($counts === []) {
            return null;
        }

        $answer = ['package' => self::PACKAGE, 'locations' => array_keys($counts), 'found' => array_sum($counts)];
        // Anything but an explicit false is a dry run: an erase never happens by omission.
        $dryRun = ($payload['dry_run'] ?? true) !== false;

        if ($action === 'export' && !$dryRun) {
            $answer['exported'] = $data->export($userId);
        }

        if ($action === 'erase' && !$dryRun) {
            $erasureId = $payload['erasure_id'] ?? null;
            // Without an actor and a reason this throws; aFina then lists the package as failed.
            $answer['erased'] = $data->erase($userId, is_string($payload['actor'] ?? null) ? $payload['actor'] : '',
                is_string($payload['reason'] ?? null) ? $payload['reason'] : '', is_scalar($erasureId) ? (string) $erasureId : null);
        }

        return $answer;
    }

    /** A web user id above 0, as aFina passes it (`"42"`); anything else names nobody here. */
    public static function userId(mixed $value): ?int
    {
        if (is_int($value)) {
            $value = (string) $value;
        }

        return is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/D', $value) === 1 && (int) $value <= 4294967295 ? (int) $value : null;
    }

    private static function shared(): bool
    {
        return class_exists(SharedSubject::class) && SharedSubject::enabled();
    }
}
