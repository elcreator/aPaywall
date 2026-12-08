<?php

namespace Elcreator\aPaywall;

use Elcreator\aPaywall\Access\MembershipRepository;
use Elcreator\aPaywall\Access\RequiredLevels;
use Elcreator\aPaywall\Cache\CachePolicy;
use Elcreator\aPaywall\Levels\Level;
use Elcreator\aPaywall\Levels\Levels;
use Elcreator\aPaywall\Support\Site;
use Elcreator\aPaywall\Support\Text;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;

/**
 * Levels of readers and documents. `paywall()` returns this service in templates.
 *
 * A level is read from the user's EVO groups in the database, never from the session, so a change
 * made elsewhere (a webhook in a worker) counts on the next call. Anything asked about the current
 * reader marks the response as level-dependent (CachePolicy).
 *
 * With `cache_type = 2` the page cache key covers sign-in state, level and document groups, which is
 * all the answers below depend on, except userId(): output that names the user is uncached-only.
 */
final class Paywall
{
    /** @var array{0: int, 1: Level}|null the current reader, for this request only */
    private ?array $current = null;

    /** @var array{0: int, 1: list<int>}|null the current reader's document groups, for this request only */
    private ?array $currentGroups = null;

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
     * The code of the level a document needs. Null, and locked for every level, for a document that
     * does not exist and for a private document that no level opens (its document groups are open to
     * no level's user group).
     */
    public function requiredLevel(int $documentId): ?string
    {
        $need = $this->required->forDocuments([$documentId])[$documentId] ?? null;

        return $need !== null && $this->required->openedByLevel($documentId) ? $need : null;
    }

    /**
     * Whether the user (the current reader by default) may read a document. A public document needs
     * the level of its TV. A private document needs that level and, as the core checks it, one of its
     * document groups among the reader's, read from the database (two user groups may grant the same
     * level while only one of them opens the document).
     */
    public function canRead(int $documentId, ?int $userId = null): bool
    {
        return !$this->verdict($documentId, $this->levelOf($userId), $this->documentGroupsOf($userId))[0];
    }

    public function locked(int $documentId, ?int $userId = null): bool
    {
        return !$this->canRead($documentId, $userId);
    }

    /**
     * The document groups a user may read, as the core computes them at sign-in; of the current
     * reader when `$userId` is null.
     *
     * @return list<int>
     */
    public function documentGroupsOf(?int $userId = null): array
    {
        if ($userId !== null) {
            return $this->members->documentGroupIds($userId);
        }

        $current = $this->site->userId();

        if ($this->currentGroups === null || $this->currentGroups[0] !== $current) {
            $this->currentGroups = [$current, $this->members->documentGroupIds($current)];
        }

        return $this->currentGroups[1];
    }

    /**
     * Locked or not, and the level to name: null when no level would open the document for this
     * reader (missing, opened by no level, or a private document whose groups the reader lacks
     * although they have the level), which shows as "Restricted".
     *
     * @param list<int> $readerGroups
     * @return array{0: bool, 1: Level|null}
     */
    private function verdict(int $documentId, Level $reader, array $readerGroups): array
    {
        $need = $this->requiredLevel($documentId);

        if ($need === null) {
            return [true, null];
        }

        $level = $this->levels->resolve($need);

        if (!$this->levels->allows($reader->code, $level->code)) {
            return [true, $level];
        }

        $groups = $this->required->documentGroups($documentId);

        if ($groups !== null && array_intersect($groups, $readerGroups) === []) {
            return [true, null];
        }

        return [false, $level];
    }

    /**
     * Adds `paywall_level`, `paywall_label` and `paywall_locked` to listing rows, and drops `content`
     * from the locked ones, so a listing never carries their text.
     *
     * Rows keep their type when it can carry the fields: an array stays an array, an Eloquent model
     * comes back as a copy with the fields set as attributes (the given model is not changed). Any
     * other object (Arrayable, JsonSerializable, a plain object) comes back as an array.
     *
     * Rows follow canRead(). A row that matches no document (no id, or a document that no longer
     * exists), a private document that no level opens, and a private document whose groups the
     * reader lacks although they have its level are locked with `paywall_level` null and the
     * "Restricted" label: no upgrade would open them. Whether a
     * row is listed at all is the listing query's decision (the core's `withoutProtected()` scope
     * already leaves out what the reader's groups cannot open).
     *
     * @param iterable<array<string, mixed>|object> $rows
     * @return list<array<string, mixed>|Model>
     */
    public function listing(iterable $rows, string $idKey = 'id'): array
    {
        $rows = is_array($rows) ? array_values($rows) : iterator_to_array($rows, false);
        $ids = array_map(static fn ($row): int => (int) (self::fields($row)[$idKey] ?? 0), $rows);
        $this->required->forDocuments($ids);
        $reader = $this->levelOf();
        $readerGroups = $this->documentGroupsOf();
        $out = [];

        foreach ($rows as $i => $row) {
            [$locked, $level] = $this->verdict($ids[$i], $reader, $readerGroups);
            $out[] = self::annotate($row, $level?->code, $level?->label ?? Text::get('lock_restricted'), $locked);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function fields(mixed $row): array
    {
        return match (true) {
            is_array($row) => $row,
            $row instanceof Model => $row->getAttributes(),
            $row instanceof Arrayable => (array) $row->toArray(),
            $row instanceof \JsonSerializable => (array) $row->jsonSerialize(),
            is_object($row) => get_object_vars($row),
            default => [],
        };
    }

    /** @return array<string, mixed>|Model */
    private static function annotate(mixed $row, ?string $level, string $label, bool $locked): array|Model
    {
        $values = ['paywall_level' => $level, 'paywall_label' => $label, 'paywall_locked' => $locked];

        if ($row instanceof Model) {
            $copy = clone $row;
            if ($locked) {
                $copy->offsetUnset('content');
            }

            return $copy->forceFill($values);
        }

        $fields = self::fields($row);
        if ($locked) {
            unset($fields['content']);
        }

        return array_merge($fields, $values);
    }

    /** A lock mark with the level's label for a document the reader cannot read; '' otherwise. */
    public function lockIcon(int $documentId): string
    {
        [$locked, $level] = $this->verdict($documentId, $this->levelOf(), $this->documentGroupsOf());

        if (!$locked) {
            return '';
        }

        $label = $level?->label ?? Text::get('lock_restricted');

        return '<span class="paywall-lock"' . ($level === null ? '' : ' data-paywall-level="' . Text::e($level->code) . '"') . '>'
            . '<svg class="paywall-lock__icon" width="12" height="12" viewBox="0 0 16 16" aria-hidden="true" focusable="false">'
            . '<path fill="currentColor" d="M8 1a4 4 0 0 0-4 4v2H3a1 1 0 0 0-1 1v6a1 1 0 0 0 1 1h10a1 1 0 0 0 1-1V8a1 1 0 0 0-1-1h-1V5a4 4 0 0 0-4-4Zm-2 6V5a2 2 0 1 1 4 0v2H6Z"/>'
            . '</svg> <span class="paywall-lock__label">' . Text::html('lock_label', ['level' => $label]) . '</span></span>';
    }

    /** Forgets the current reader's level, e.g. after their groups changed in this request. */
    public function forget(): void
    {
        $this->current = null;
        $this->currentGroups = null;
    }
}
