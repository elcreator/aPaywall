<?php

namespace Elcreator\aPaywall\Privacy;

use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Review\ReviewSource;
use Elcreator\aPaywall\Support\Text;
use Elcreator\aPaywall\Support\Times;
use Illuminate\Database\ConnectionInterface;

/**
 * aFina's Reviews tab lists every erasure that kept withdrawal waivers or manager notes: they lost the user id but are tied to the
 * person through the order, so the owner deletes them once their retention period ends and then closes the review.
 * Registered only with aFina installed.
 */
final class ErasureReviews implements ReviewSource
{
    public const KEY = 'apaywall_erasure';
    public const CODE = 'waivers_kept';
    /** An erasure that kept no waiver but kept manager notes (text that may name the person). */
    public const NOTES_CODE = 'notes_kept';

    public function __construct(private readonly ConnectionInterface $db)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return Text::NAMESPACE . '::global.erasure_reviews';
    }

    public function openCount(?\DateTimeInterface $since = null): int
    {
        if ($since === null) {
            return $this->query()->count();
        }

        $from = $since->getTimestamp();
        // Rows without seconds hold the wall time of their own zone; of two moments the later one, so none is missed.
        $older = $this->query()->whereNull('created_ts')->whereNotNull('created_at')->get(['created_at', 'day_zone'])
            ->filter(static fn (object $row): bool => max(Times::moments((string) $row->created_at, $row->day_zone ?: Times::zone())) >= $from);

        return $this->query()->where('created_ts', '>=', $from)->count() + $older->count();
    }

    public function open(int $page, array $filters = []): array
    {
        $code = $filters['code'] ?? null;

        if ($code !== null && $code !== self::CODE && $code !== self::NOTES_CODE) {
            return [];
        }

        return $this->query($code)->orderBy('id')->forPage(max(1, $page), self::PAGE_SIZE)->get()
            ->map(fn (object $row): ReviewItem => $this->item($row))->all();
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
        $this->close('resolved', $id, $actor, $reason);
    }

    public function dismiss(string $id, string $actor, string $reason): void
    {
        $this->close('dismissed', $id, $actor, $reason);
    }

    private function close(string $how, string $id, string $actor, string $reason): void
    {
        // One conditional update: of two operators closing it at once, only one wins.
        $closed = ctype_digit($id) ? $this->query()->where('id', (int) $id)->update([
            'review' => $how,
            'reviewed_by' => mb_substr($actor, 0, 64),
            'review_reason' => mb_substr($reason, 0, 191),
            // The operator has dealt with the notes; the audit row keeps no such text afterwards.
            'kept_notes' => null,
        ] + Times::stamp('reviewed')) : 0;

        if ($closed !== 1) {
            throw new ReviewException('Erasure review ' . mb_substr($id, 0, 32) . ' is unknown or not open.');
        }
    }

    private function query(?string $code = null)
    {
        $query = $this->db->table(SubjectData::ERASURES)->whereNull('review');
        $notes = static fn ($q) => $q->whereNotNull('kept_notes')->where('kept_notes', '!=', '[]');

        return match ($code) {
            self::CODE => $query->where('kept_waivers', '!=', '[]'),
            self::NOTES_CODE => $query->where('kept_waivers', '=', '[]')->where($notes),
            default => $query->where(static fn ($q) => $q->where('kept_waivers', '!=', '[]')->orWhere($notes)),
        };
    }

    private static function recordedAt(object $row): \DateTimeImmutable
    {
        $zone = new \DateTimeZone((string) ($row->day_zone ?? '') ?: Times::zone());

        return $row->created_ts === null ? new \DateTimeImmutable((string) $row->created_at, $zone)
            : (new \DateTimeImmutable('@' . $row->created_ts))->setTimezone($zone);
    }

    private function item(object $row): ReviewItem
    {
        $orders = array_map(
            static fn (array $o): string => $o['order_source'] . ':' . $o['order_id'] . ($o['environment'] === 'live' ? '' : ' (' . $o['environment'] . ')'),
            (array) json_decode((string) $row->kept_waivers, true),
        );

        $notes = array_map(
            static fn (array $n): string => $n['source'] . ($n['ref'] !== '' ? ':' . $n['ref'] : '') . ' "' . $n['note'] . '"',
            (array) json_decode((string) $row->kept_notes, true),
        );
        $waivers = $orders !== [];
        $remedy = ($waivers ? Text::get('erasure_review_remedy', ['orders' => implode(', ', $orders)]) . ' ' : '')
            . ($notes !== [] ? Text::get('erasure_review_notes', ['notes' => implode('; ', $notes)]) : '');

        return new ReviewItem(
            (string) $row->id,
            $waivers ? self::CODE : self::NOTES_CODE,
            'erasure:' . ($row->erasure_id !== '' ? $row->erasure_id : 'apaywall-' . $row->id),
            self::recordedAt($row),
            $waivers ? Text::get('erasure_review_title', ['count' => count($orders)]) : Text::get('erasure_review_notes_title', ['count' => count($notes)]),
            trim($remedy),
            ['orders' => implode(', ', $orders), 'erasure_id' => (string) $row->erasure_id],
        );
    }
}
