<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\ListExtension;

use App\Allocation\Application\ListExtension\AllocationListExtensionFilter;
use App\Allocation\Application\ListExtension\AllocationListExtensionInterface;
use App\Allocation\Application\ListExtension\AllocationListExtensionRegistry;
use App\User\Domain\Entity\User;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AllocationListExtensionRegistryTest extends TestCase
{
    /**
     * @param array<string, mixed>  $query
     * @param array<string, string> $expected
     */
    #[DataProvider('activeFilterProvider')]
    public function testOnlyChoiceValuesOfAvailableExtensionsAreActive(array $query, array $expected): void
    {
        $registry = new AllocationListExtensionRegistry([
            $this->extension('encounter', available: true),
            $this->extension('hidden', available: false),
        ]);

        $active = $registry->activeFilters($query, new User());

        self::assertSame($expected, $active);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, string>}>
     */
    public static function activeFilterProvider(): iterable
    {
        yield 'choice of an available extension, others dropped' => [['encounter' => 'with', 'hidden' => 'with', 'other' => 'x'], ['encounter' => 'with']];
        yield 'value outside the choices' => [['encounter' => 'maybe'], []];
        yield 'array value' => [['encounter' => ['with']], []];
    }

    /**
     * @param array<string, string> $filters
     * @param list<string>          $expected
     */
    #[DataProvider('columnsShownByProvider')]
    public function testAFilterValueCanShowItsColumn(array $filters, array $expected): void
    {
        $registry = new AllocationListExtensionRegistry([$this->extension('encounter', available: true)]);

        $columns = $registry->columnsShownBy($filters, new User());

        self::assertSame($expected, $columns);
    }

    /**
     * @return iterable<string, array{array<string, string>, list<string>}>
     */
    public static function columnsShownByProvider(): iterable
    {
        yield 'value that shows the column' => [['encounter' => 'with'], ['encounter']];
        yield 'value that shows no column' => [['encounter' => 'without'], []];
    }

    /**
     * @param list<string>                         $visibleColumns
     * @param list<array<string, int|string|null>> $expected
     */
    #[DataProvider('withCellsProvider')]
    public function testCellsAreAddedOnlyForVisibleColumns(array $visibleColumns, array $expected): void
    {
        $registry = new AllocationListExtensionRegistry([$this->extension('encounter', available: true)]);
        $rows = [['id' => 7, 'hospital_id' => 3], ['id' => 8, 'hospital_id' => null]];

        $withCells = $registry->withCells($rows, $visibleColumns, new User());

        self::assertSame($expected, $withCells);
    }

    /**
     * @return iterable<string, array{list<string>, list<array<string, int|string|null>>}>
     */
    public static function withCellsProvider(): iterable
    {
        yield 'one visible extension column' => [
            ['encounter'],
            [['id' => 7, 'hospital_id' => 3, 'encounter' => 'encounter-7'], ['id' => 8, 'hospital_id' => null, 'encounter' => null]],
        ];
        // Every visible column of an extension is answered by one call.
        yield 'all visible columns of the extension' => [
            ['encounter_detail', 'encounter'],
            [['id' => 7, 'hospital_id' => 3, 'encounter' => 'encounter-7', 'encounter_detail' => 'encounter_detail-7'], ['id' => 8, 'hospital_id' => null, 'encounter' => null, 'encounter_detail' => null]],
        ];
        yield 'no extension column visible' => [
            ['timestamps'],
            [['id' => 7, 'hospital_id' => 3], ['id' => 8, 'hospital_id' => null]],
        ];
    }

    public function testKeysMustBeUniqueAndSimple(): void
    {
        $this->expectException(\LogicException::class);

        new AllocationListExtensionRegistry([$this->extension('encounter', true), $this->extension('encounter', true)]);
    }

    public function testInvalidKeysAreRejected(): void
    {
        $this->expectException(\LogicException::class);

        new AllocationListExtensionRegistry([$this->extension('Encounter-Id', true)]);
    }

    private function extension(string $key, bool $available): AllocationListExtensionInterface
    {
        return new readonly class($key, $available) implements AllocationListExtensionInterface {
            public function __construct(private string $key, private bool $available)
            {
            }

            #[\Override]
            public function key(): string
            {
                return $this->key;
            }

            #[\Override]
            public function isAvailableFor(?User $user): bool
            {
                return $this->available;
            }

            #[\Override]
            public function filter(): AllocationListExtensionFilter
            {
                return new AllocationListExtensionFilter('label', 'all', ['with' => 'with', 'without' => 'without'], 'messages');
            }

            #[\Override]
            public function applyFilter(QueryBuilder $query, string $value, ?User $user): void
            {
            }

            #[\Override]
            public function columns(): array
            {
                return [
                    ['key' => $this->key, 'label' => 'label', 'type' => 'custom', 'visible' => false],
                    ['key' => $this->key.'_detail', 'label' => 'detail', 'type' => 'custom', 'visible' => false],
                ];
            }

            #[\Override]
            public function columnsShownFor(string $filterValue): array
            {
                return 'with' === $filterValue ? [$this->key] : [];
            }

            #[\Override]
            public function cellsFor(array $rows, array $visibleColumns, ?User $user): array
            {
                $cells = [];
                foreach ($visibleColumns as $column) {
                    $cells[$column] = [7 => $column.'-7'];
                }

                return $cells;
            }

            #[\Override]
            public function dataTables(): array
            {
                return ['encounter'];
            }
        };
    }
}
