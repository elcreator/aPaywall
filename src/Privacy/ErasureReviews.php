<?php

namespace Elcreator\aPaywall\Privacy;

use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Review\ReviewSource;
use Elcreator\aPaywall\Support\Text;
use Illuminate\Database\ConnectionInterface;

/**
 * aFina's Reviews tab lists every erasure that kept withdrawal waivers: they lost the user id but are tied to the
 * person through the order, so the owner deletes them once their retention period ends and then closes the review.
 * Registered only with aFina installed.
 */
final class ErasureReviews implements ReviewSource
{
    public const KEY = 'apaywall_erasure';
    public const CODE = 'waivers_kept';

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
        return $this->query()->when($since !== null, static fn ($q) => $q->where('created_at', '>=', $since->format('Y-m-d H:i:s')))->count();
    }

    public function open(int $page, array $filters = []): array
    {
        if (($filters['code'] ?? self::CODE) !== self::CODE) {
            return [];
        }

        return $this->query()->orderBy('created_at')->orderBy('id')->forPage(max(1, $page), self::PAGE_SIZE)->get()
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
            'reviewed_at' => date('Y-m-d H:i:s'),
        ]) : 0;

        if ($closed !== 1) {
            throw new ReviewException('Erasure review ' . mb_substr($id, 0, 32) . ' is unknown or not open.');
        }
    }

    private function query()
    {
        return $this->db->table(SubjectData::ERASURES)->whereNull('review')->where('kept_waivers', '!=', '[]');
    }

    private function item(object $row): ReviewItem
    {
        $orders = array_map(
            static fn (array $o): string => $o['order_source'] . ':' . $o['order_id'] . ($o['environment'] === 'live' ? '' : ' (' . $o['environment'] . ')'),
            (array) json_decode((string) $row->kept_waivers, true),
        );

        return new ReviewItem(
            (string) $row->id,
            self::CODE,
            'erasure:' . ($row->erasure_id !== '' ? $row->erasure_id : 'apaywall-' . $row->id),
            new \DateTimeImmutable((string) $row->created_at),
            Text::get('erasure_review_title', ['count' => count($orders)]),
            Text::get('erasure_review_remedy', ['orders' => implode(', ', $orders)]),
            ['orders' => implode(', ', $orders), 'erasure_id' => (string) $row->erasure_id],
        );
    }
}
