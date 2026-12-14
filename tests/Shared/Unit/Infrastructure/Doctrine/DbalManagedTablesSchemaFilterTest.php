<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Doctrine;

use App\Shared\Application\Database\DbalManagedTablesInterface;
use App\Shared\Infrastructure\Doctrine\DbalManagedTablesSchemaFilter;
use Doctrine\DBAL\Schema\AbstractAsset;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Sequence;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DbalManagedTablesSchemaFilterTest extends TestCase
{
    #[DataProvider('hiddenAssetNames')]
    public function testHidesListedTablesAndTheirSequences(string $asset): void
    {
        $filter = new DbalManagedTablesSchemaFilter([$this->provider(['closure_event', 'generation_run'])]);

        $kept = $filter($asset);

        self::assertFalse($kept);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hiddenAssetNames(): iterable
    {
        yield 'table' => ['closure_event'];
        yield 'qualified table' => ['public.closure_event'];
        yield 'sequence' => ['closure_event_id_seq'];
        yield 'second table' => ['generation_run'];
        yield 'second sequence' => ['generation_run_id_seq'];
    }

    #[DataProvider('keptAssetNames')]
    public function testKeepsEveryOtherAsset(string $asset): void
    {
        $filter = new DbalManagedTablesSchemaFilter([$this->provider(['generation_run'])]);

        $kept = $filter($asset);

        self::assertTrue($kept);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function keptAssetNames(): iterable
    {
        yield 'other table' => ['allocation'];
        yield 'other sequence' => ['allocation_id_seq'];
        yield 'table sharing the prefix of a listed table' => ['generation_run_hospital'];
        yield 'messenger table' => ['messenger_messages'];
    }

    /**
     * SchemaTool passes table and sequence objects instead of names, qualified or not.
     */
    #[DataProvider('assetObjects')]
    public function testReadsTheNameOfSchemaAssetObjects(Table|Sequence $asset, bool $expectedKept): void
    {
        $filter = new DbalManagedTablesSchemaFilter([$this->provider(['closure_event'])]);

        $kept = $filter($asset);

        self::assertSame($expectedKept, $kept);
    }

    /**
     * @return iterable<string, array{Table|Sequence, bool}>
     */
    public static function assetObjects(): iterable
    {
        $column = Column::editor()->setUnquotedName('id')->setTypeName(Types::INTEGER)->create();

        yield 'qualified listed table' => [Table::editor()->setUnquotedName('closure_event', 'public')->setColumns($column)->create(), false];
        yield 'listed sequence' => [Sequence::editor()->setUnquotedName('closure_event_id_seq')->create(), false];
        yield 'other table' => [Table::editor()->setUnquotedName('allocation')->setColumns($column)->create(), true];
    }

    public function testKeepsAssetsWithoutAName(): void
    {
        $filter = new DbalManagedTablesSchemaFilter([$this->provider(['closure_event'])]);

        self::assertTrue($filter(self::createStub(AbstractAsset::class)));
    }

    public function testWithoutProvidersNothingIsHidden(): void
    {
        $filter = new DbalManagedTablesSchemaFilter();

        $kept = $filter('closure_event');

        self::assertTrue($kept);
    }

    /**
     * @param list<string> $tables
     */
    private function provider(array $tables): DbalManagedTablesInterface
    {
        return new readonly class($tables) implements DbalManagedTablesInterface {
            /**
             * @param list<string> $tables
             */
            public function __construct(private array $tables)
            {
            }

            #[\Override]
            public function tables(): array
            {
                return $this->tables;
            }
        };
    }
}
