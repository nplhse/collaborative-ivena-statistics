<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\UI\Twig;

use App\Allocation\Application\ListExtension\AllocationListExtensionFilter;
use App\Allocation\Application\ListExtension\AllocationListExtensionInterface;
use App\Allocation\Application\ListExtension\AllocationListExtensionRegistry;
use App\Allocation\UI\Twig\AllocationListColumns;
use App\Shared\UI\Twig\DataTable\DataTableColumn;
use App\User\Domain\Entity\User;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\TestCase;

final class AllocationListColumnsTest extends TestCase
{
    public function testDefaultViewKeepsTheFormerColumnsAndPageSize(): void
    {
        $schema = new AllocationListColumns()->preferenceSchema();

        self::assertSame(AllocationListColumns::PREFERENCE_KEY, $schema->key);
        self::assertSame(
            ['timestamps', 'age', 'hospital', 'indication', 'urgency', 'properties', 'actions'],
            $schema->defaultVisibleColumns,
        );
        self::assertSame(['timestamps'], $schema->requiredColumns);
        self::assertSame(50, $schema->defaultPageSize);
        self::assertSame('arrivalAt', $schema->defaultSortBy);
        self::assertSame('desc', $schema->defaultOrderBy);
    }

    public function testSortingStaysOnTheKeysetKeys(): void
    {
        $sortKeys = array_values(array_map(
            static fn (DataTableColumn $column): string => $column->resolvedSortKey(),
            array_filter($this->columns(), static fn (DataTableColumn $column): bool => $column->sortable),
        ));

        self::assertEqualsCanonicalizing(AllocationListColumns::SORT_KEYS, $sortKeys);
    }

    public function testJoinedColumnsAreOptionalPickerColumns(): void
    {
        $optional = array_map(
            static fn (DataTableColumn $column): string => $column->key,
            array_filter($this->columns(), static fn (DataTableColumn $column): bool => $column->configurable && !$column->visible),
        );

        self::assertSame([], array_diff(AllocationListColumns::JOINED_COLUMNS, $optional));
    }

    public function testExtensionColumnsComeBeforeTheRowAction(): void
    {
        $columns = new AllocationListColumns(new AllocationListExtensionRegistry([$this->extension(available: true)]));

        $keys = array_column($columns->columnsFor(new User()), 'key');

        self::assertSame(['encounter', 'encounter_detail', 'actions'], \array_slice($keys, -3));
    }

    public function testExtensionColumnKeysListTheColumnsOfAvailableExtensions(): void
    {
        $columns = new AllocationListColumns(new AllocationListExtensionRegistry([$this->extension(available: true)]));

        $keys = $columns->extensionColumnKeys(new User());

        self::assertSame(['encounter', 'encounter_detail'], $keys);
    }

    public function testExtensionColumnsAreLeftOutForUsersWithoutTheExtension(): void
    {
        $columns = new AllocationListColumns(new AllocationListExtensionRegistry([$this->extension(available: false)]));

        $keys = array_column($columns->columnsFor(new User()), 'key');

        self::assertNotContains('encounter', $keys);
    }

    public function testPreferenceSchemaKeepsExtensionColumnsForEveryone(): void
    {
        // The preference schema keeps the column for everyone, so a saved choice is not lost.
        $columns = new AllocationListColumns(new AllocationListExtensionRegistry([$this->extension(available: false)]));

        $schema = $columns->preferenceSchema();

        self::assertContains('encounter', $schema->columnOrder);
    }

    /**
     * @return list<DataTableColumn>
     */
    private function columns(): array
    {
        return array_map(DataTableColumn::fromArray(...), AllocationListColumns::columns());
    }

    private function extension(bool $available): AllocationListExtensionInterface
    {
        return new readonly class($available) implements AllocationListExtensionInterface {
            public function __construct(private bool $available)
            {
            }

            #[\Override]
            public function key(): string
            {
                return 'encounter';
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
                    ['key' => 'encounter', 'label' => 'label', 'type' => 'custom', 'visible' => false],
                    ['key' => 'encounter_detail', 'label' => 'detail', 'type' => 'custom', 'visible' => false],
                ];
            }

            #[\Override]
            public function columnsShownFor(string $filterValue): array
            {
                return [];
            }

            #[\Override]
            public function cellsFor(array $rows, array $visibleColumns, ?User $user): array
            {
                return [];
            }

            #[\Override]
            public function dataTables(): array
            {
                return ['encounter'];
            }
        };
    }
}
