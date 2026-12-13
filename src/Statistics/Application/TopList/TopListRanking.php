<?php

declare(strict_types=1);

namespace App\Statistics\Application\TopList;

use App\Statistics\Application\CellSuppression\CellSuppression;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;

final readonly class TopListRanking
{
    public const string UNKNOWN_SENTINEL = 'Unknown';

    public const string UNKNOWN_TRANSLATION_KEY = 'stats.top_lists.unknown';

    /**
     * @param list<TopListRankedRow> $rows
     * @param bool                   $complete whether the rows hold every value, so that they add up to the total
     */
    public function __construct(
        public array $rows,
        public int $totalAllocations,
        public bool $truncated = false,
        public bool $complete = false,
    ) {
    }

    /**
     * Callers fetch one row more than the limit: only a further row tells a list that fills the limit exactly (and
     * holds every value) from one with more values. The extra row is never shown.
     *
     * @param list<array{label: string, count: int, entityId?: ?int, indicationId?: ?int, publicId?: ?string, hospitalIds?: list<int>}> $rows  up to $limit + 1 rows
     * @param int                                                                                                                       $limit rows to show
     */
    public static function fromAggregates(array $rows, int $totalAllocations, int $limit, string $unknownLabel = self::UNKNOWN_SENTINEL): self
    {
        $complete = \count($rows) <= $limit;
        $truncated = !$complete && $limit >= TopListLimit::ALL_SAFETY_CAP;
        $rows = \array_slice($rows, 0, $limit);

        $ranked = [];
        $rank = 1;
        foreach ($rows as $row) {
            $count = $row['count'];
            $entityId = $row['entityId'] ?? $row['indicationId'] ?? null;
            $publicId = $row['publicId'] ?? null;
            $ranked[] = new TopListRankedRow(
                null !== $entityId ? (string) $entityId : 'unknown',
                self::localizeLabel($row['label'], $unknownLabel),
                $count,
                $totalAllocations > 0 ? round(100 * $count / $totalAllocations, 1) : 0.0,
                $rank,
                $entityId,
                $publicId,
                $row['hospitalIds'] ?? [],
            );
            ++$rank;
        }

        return new self($ranked, $totalAllocations, $truncated, $complete);
    }

    /**
     * Hides small cells from a restricted viewer (#1858). In a complete ranking the rows add up to the total, so a
     * single hidden row gets a complementary one.
     *
     * @param list<int>|null $ownHospitalIds null for viewers who see every cell
     */
    public function withCellSuppression(?array $ownHospitalIds): self
    {
        if (null === $ownHospitalIds) {
            return $this;
        }

        $cells = [];
        foreach ($this->rows as $index => $row) {
            $cells[$index] = ['cases' => $row->count, 'hospitalIds' => $row->hospitalIds];
        }

        if ($this->complete) {
            $hidden = CellSuppression::partition($cells, $ownHospitalIds);
        } else {
            $hidden = [];
            foreach ($cells as $index => $cell) {
                $reason = CellSuppression::reason($cell['cases'], $cell['hospitalIds'], $ownHospitalIds);
                if ($reason instanceof CellSuppressionReason) {
                    $hidden[$index] = $reason;
                }
            }
        }

        $rows = [];
        foreach ($this->rows as $index => $row) {
            $rows[] = isset($hidden[$index]) ? $row->suppressed($hidden[$index]) : $row;
        }

        return new self($rows, $this->totalAllocations, $this->truncated, $this->complete);
    }

    public function hasSuppressedRows(): bool
    {
        return array_any($this->rows, static fn (TopListRankedRow $row): bool => $row->suppression instanceof CellSuppressionReason);
    }

    public static function localizeLabel(string $label, string $unknownLabel): string
    {
        return '' === $label || self::UNKNOWN_SENTINEL === $label ? $unknownLabel : $label;
    }

    public function count(): int
    {
        return \count($this->rows);
    }

    public function pageSlice(int $page, int $pageSize): self
    {
        if ($pageSize < 1 || [] === $this->rows) {
            return $this;
        }

        $lastPage = max(1, (int) ceil(\count($this->rows) / $pageSize));
        $page = min(max(1, $page), $lastPage);
        $offset = ($page - 1) * $pageSize;

        return new self(
            \array_slice($this->rows, $offset, $pageSize),
            $this->totalAllocations,
            $this->truncated,
            $this->complete,
        );
    }
}
