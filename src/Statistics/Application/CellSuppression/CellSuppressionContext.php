<?php

declare(strict_types=1);

namespace App\Statistics\Application\CellSuppression;

/**
 * The small-cell rule (#1858) for one page result: the viewer's own hospitals (null for viewers who see every cell)
 * and the hospitals behind each cell, by cell key. Cell keys are chosen by the query that delivers them, e.g.
 * "cpr", "gender.M", "age_group.18-29", "time_series.2026-03", "day_time.1.2".
 */
final readonly class CellSuppressionContext
{
    /**
     * @param list<int>|null           $ownHospitalIds
     * @param array<string, list<int>> $hospitalsByCell
     */
    public function __construct(
        public ?array $ownHospitalIds,
        public array $hospitalsByCell = [],
    ) {
    }

    public static function none(): self
    {
        return new self(null);
    }

    public function isActive(): bool
    {
        return null !== $this->ownHospitalIds;
    }

    /**
     * @param array<string, list<int>> $hospitalsByCell
     */
    public function with(array $hospitalsByCell): self
    {
        return new self($this->ownHospitalIds, array_merge($this->hospitalsByCell, $hospitalsByCell));
    }

    /**
     * A single cell, not part of a partition (e.g. one clinical feature).
     */
    public function reason(string $key, int $cases): ?CellSuppressionReason
    {
        if (null === $this->ownHospitalIds) {
            return null;
        }

        return CellSuppression::reason($cases, $this->hospitalsByCell[$key] ?? [], $this->ownHospitalIds);
    }

    /**
     * Cells that add up to a shown total, with secondary suppression (see {@see CellSuppression::partition()}).
     *
     * @param array<string, int> $casesByKey
     *
     * @return array<string, CellSuppressionReason> hidden cells only
     */
    public function partition(array $casesByKey): array
    {
        if (null === $this->ownHospitalIds) {
            return [];
        }

        return CellSuppression::partition($this->cells($casesByKey), $this->ownHospitalIds);
    }

    /**
     * Whether these hidden cells of a partition can be calculated from its total and its shown cells: there is only
     * one, or together they are still too small.
     *
     * @param array<string, int> $hiddenCasesByKey
     */
    public function needsComplement(array $hiddenCasesByKey): bool
    {
        return null !== $this->ownHospitalIds
            && CellSuppression::needsComplement($this->cells($hiddenCasesByKey), array_keys($hiddenCasesByKey), $this->ownHospitalIds);
    }

    /**
     * @param array<string, int> $casesByKey
     *
     * @return array<string, array{cases: int, hospitalIds: list<int>}>
     */
    private function cells(array $casesByKey): array
    {
        $cells = [];
        foreach ($casesByKey as $key => $cases) {
            $cells[$key] = ['cases' => $cases, 'hospitalIds' => $this->hospitalsByCell[$key] ?? []];
        }

        return $cells;
    }
}
