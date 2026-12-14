<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\UI\Twig\DataTable;

use App\Shared\UI\Twig\DataTable\DataTableArrayRows;
use PHPUnit\Framework\TestCase;

final class DataTableArrayRowsTest extends TestCase
{
    private const array SORT_KEYS = ['name', 'open', 'newest'];

    /**
     * @return list<array{id: int, name: string, open: int, newest: ?\DateTimeImmutable}>
     */
    private function rows(): array
    {
        return [
            ['id' => 3, 'name' => 'Klinikum Nord', 'open' => 2, 'newest' => new \DateTimeImmutable('2026-11-02')],
            ['id' => 1, 'name' => 'alpha Hospital', 'open' => 5, 'newest' => null],
            ['id' => 2, 'name' => 'Klinikum Süd', 'open' => 2, 'newest' => new \DateTimeImmutable('2026-11-10')],
        ];
    }

    public function testSortsByNameWithoutRegardToCase(): void
    {
        $rows = DataTableArrayRows::apply($this->rows(), '', 'name', 'asc', self::SORT_KEYS, 'name');

        self::assertSame([1, 3, 2], array_column($rows, 'id'));
    }

    public function testEqualValuesKeepTheNameOrderInBothDirections(): void
    {
        self::assertSame([3, 2, 1], array_column(DataTableArrayRows::apply($this->rows(), '', 'open', 'asc', self::SORT_KEYS, 'name'), 'id'));
        self::assertSame([1, 3, 2], array_column(DataTableArrayRows::apply($this->rows(), '', 'open', 'desc', self::SORT_KEYS, 'name'), 'id'));
    }

    public function testEmptyValuesSortLastInBothDirections(): void
    {
        self::assertSame([3, 2, 1], array_column(DataTableArrayRows::apply($this->rows(), '', 'newest', 'asc', self::SORT_KEYS, 'name'), 'id'));
        self::assertSame([2, 3, 1], array_column(DataTableArrayRows::apply($this->rows(), '', 'newest', 'desc', self::SORT_KEYS, 'name'), 'id'));
    }

    public function testAnUnknownSortKeyFallsBackToTheDefault(): void
    {
        $rows = DataTableArrayRows::apply($this->rows(), '', 'id; DROP', 'desc', self::SORT_KEYS, 'name');

        self::assertSame([2, 3, 1], array_column($rows, 'id'));
    }

    public function testSearchMatchesPartOfTheNameWithoutRegardToCase(): void
    {
        $rows = DataTableArrayRows::apply($this->rows(), '  KLINIKUM s ', 'name', 'asc', self::SORT_KEYS, 'name');

        self::assertSame([2], array_column($rows, 'id'));
    }

    public function testEmptyInputGivesNoRows(): void
    {
        self::assertSame([], DataTableArrayRows::apply([], 'x', 'name', 'asc', self::SORT_KEYS, 'name'));
    }
}
