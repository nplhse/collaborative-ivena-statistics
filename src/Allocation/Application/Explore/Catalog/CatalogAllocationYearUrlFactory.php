<?php

declare(strict_types=1);

namespace App\Allocation\Application\Explore\Catalog;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Builds Allocation-list drill-down URLs for catalog yearly coverage cells.
 */
final readonly class CatalogAllocationYearUrlFactory
{
    public const string DATE_QUERY_FORMAT = 'Y-m-d';

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @param array<string, bool|float|int|string>              $entityFilters
     * @param list<array{year: int, count: int, hidden?: bool}> $years         a hidden year (#1860) gets no link
     *
     * @return array<int, string>
     */
    public function forYears(array $entityFilters, array $years): array
    {
        $urls = [];
        foreach ($years as $row) {
            if ($row['count'] <= 0 || ($row['hidden'] ?? false)) {
                continue;
            }

            $year = $row['year'];
            $urls[$year] = $this->forYear($entityFilters, $year);
        }

        return $urls;
    }

    /**
     * @param array<string, bool|float|int|string> $entityFilters
     */
    public function forYear(array $entityFilters, int $year): string
    {
        return $this->urlGenerator->generate('app_explore_allocation_list', array_merge($entityFilters, [
            'createdFrom' => new \DateTimeImmutable(sprintf('%d-01-01', $year))->format(self::DATE_QUERY_FORMAT),
            'createdUntil' => new \DateTimeImmutable(sprintf('%d-12-31', $year))->format(self::DATE_QUERY_FORMAT),
        ]));
    }
}
