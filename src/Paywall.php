<?php

namespace Elcreator\aPaywall;

use Elcreator\aPaywall\Access\MembershipRepository;
use Elcreator\aPaywall\Access\RequiredLevels;
use Elcreator\aPaywall\Cache\CachePolicy;
use Elcreator\aPaywall\Levels\Level;
use Elcreator\aPaywall\Levels\Levels;
use Elcreator\aPaywall\Support\Site;
use Elcreator\aPaywall\Support\Text;

/**
 * Levels of readers and documents. `paywall()` returns this service in templates.
 *
 * A level is read from the user's EVO groups in the database, never from the session, so a change
 * made elsewhere (a webhook in a worker) counts on the next call. Anything asked about the current
 * reader marks the response as level-dependent (CachePolicy).
 */
final class Paywall
{
    /** @var array{0: int, 1: Level}|null the current reader, for this request only */
    private ?array $current = null;

    public function __construct(
        private readonly Levels $levels,
        private readonly MembershipRepository $members,
        private readonly RequiredLevels $required,
        private readonly Site $site,
        private readonly CachePolicy $cache,
    ) {
    }

    public function levels(): Levels
    {
        return $this->levels;
    }

    /** The signed-in web user, 0 for a visitor. */
    public function userId(): int
    {
        return $this->site->userId();
    }

    public function isGuest(): bool
    {
        $this->cache->markLevelDependent();

        return $this->site->userId() <= 0;
    }

    /** The level code of a user; of the current reader when `$userId` is null. */
    public function level(?int $userId = null): string
    {
        return $this->levelOf($userId)->code;
    }

    public function label(?int $userId = null): string
    {
        return $this->levelOf($userId)->label;
    }

    public function levelOf(?int $userId = null): Level
    {
        if ($userId !== null) {
            return $userId > 0 ? $this->levels->forGroupNames($this->members->groupNames($userId)) : $this->levels->lowest();
        }

        $this->cache->markLevelDependent();
        $current = $this->site->userId();

        if ($this->current === null || $this->current[0] !== $current) {
            $this->current = [$current, $this->levelOf($current)];
        }

        return $this->current[1];
    }

    /** True when the user (the current reader by default) has `$need` or a higher level. */
    public function allows(string $need, ?int $userId = null): bool
    {
        return $this->levels->allows($this->level($userId), $need);
    }

    /**
     * The code of the level a document needs; null for a private document that no level opens
     * (its document groups are open to no level's user group), which stays locked for every level.
     */
    public function requiredLevel(int $documentId): ?string
    {
        return $this->required->openedByLevel($documentId) ? $this->required->forDocument($documentId)->code : null;
    }

    public function canRead(int $documentId, ?int $userId = null): bool
    {
        $need = $this->requiredLevel($documentId);

        return $need !== null && $this->allows($need, $userId);
    }

    public function locked(int $documentId, ?int $userId = null): bool
    {
        return !$this->canRead($documentId, $userId);
    }

    /**
     * Adds `paywall_level`, `paywall_label` and `paywall_locked` to listing rows (arrays or objects
     * with an id), and drops `content` from the locked ones, so a listing never carries their text.
     *
     * A private document that no level opens stays in the list, locked for every level, with
     * `paywall_level` null: whether a row is listed at all is the listing query's decision (the
     * core's `withoutProtected()` scope already leaves out what the reader's groups cannot open).
     *
     * @param iterable<array<string, mixed>|object> $rows
     * @return list<array<string, mixed>>
     */
    public function listing(iterable $rows, string $idKey = 'id'): array
    {
        $rows = array_map(static fn ($row): array => is_object($row) ? get_object_vars($row) : (array) $row, is_array($rows) ? $rows : iterator_to_array($rows, false));
        $needs = $this->required->forDocuments(array_map(static fn (array $row): int => (int) ($row[$idKey] ?? 0), $rows));
        $reader = $this->level();
        $out = [];

        foreach ($rows as $row) {
            $id = (int) ($row[$idKey] ?? 0);

            if (isset($needs[$id]) && !$this->required->openedByLevel($id)) {
                unset($row['content']);
                $out[] = $row + ['paywall_level' => null, 'paywall_label' => Text::get('lock_restricted'), 'paywall_locked' => true];
                continue;
            }

            $need = $this->levels->resolve($needs[$id] ?? null);
            $locked = !$this->levels->allows($reader, $need->code);

            if ($locked) {
                unset($row['content']);
            }

            $out[] = $row + ['paywall_level' => $need->code, 'paywall_label' => $need->label, 'paywall_locked' => $locked];
        }

        return $out;
    }

    /** A lock mark with the level's label for a document the reader cannot read; '' otherwise. */
    public function lockIcon(int $documentId): string
    {
        if (!$this->locked($documentId)) {
            return '';
        }

        $need = $this->requiredLevel($documentId);
        $label = $need === null ? Text::get('lock_restricted') : $this->required->forDocument($documentId)->label;

        return '<span class="paywall-lock"' . ($need === null ? '' : ' data-paywall-level="' . Text::e($need) . '"') . '>'
            . '<svg class="paywall-lock__icon" width="12" height="12" viewBox="0 0 16 16" aria-hidden="true" focusable="false">'
            . '<path fill="currentColor" d="M8 1a4 4 0 0 0-4 4v2H3a1 1 0 0 0-1 1v6a1 1 0 0 0 1 1h10a1 1 0 0 0 1-1V8a1 1 0 0 0-1-1h-1V5a4 4 0 0 0-4-4Zm-2 6V5a2 2 0 1 1 4 0v2H6Z"/>'
            . '</svg> <span class="paywall-lock__label">' . Text::html('lock_label', ['level' => $label]) . '</span></span>';
    }

    /** Forgets the current reader's level, e.g. after their groups changed in this request. */
    public function forget(): void
    {
        $this->current = null;
    }
}
