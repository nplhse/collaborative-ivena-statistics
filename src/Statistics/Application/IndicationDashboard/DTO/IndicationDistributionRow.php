<?php

declare(strict_types=1);

namespace App\Statistics\Application\IndicationDashboard\DTO;

final readonly class IndicationDistributionRow
{
    public function __construct(
        public string $labelTranslationKey,
        public int $count,
        public float $percent,
        /** Text shown instead of count and share when the cell is hidden (#1858). */
        public ?string $suppressionLabel = null,
    ) {
    }

    /**
     * The number of cases the rows of a card rest on (#2996); null when a row is hidden, so that the sum cannot give
     * a hidden cell away.
     *
     * @param list<self> $rows
     */
    public static function shownCases(array $rows): ?int
    {
        $cases = 0;
        foreach ($rows as $row) {
            if (null !== $row->suppressionLabel) {
                return null;
            }
            $cases += $row->count;
        }

        return $cases;
    }
}
