<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\TimestampMigrationComparator;
use Doctrine\Migrations\Version\Version;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TimestampMigrationComparatorTest extends TestCase
{
    public function testOrdersByTimestampAcrossNamespaces(): void
    {
        $versions = [
            new Version('DoctrineMigrations\Version20261116090000'),
            new Version(\App\Tests\Fixtures\Plugin\InpatientStay\Migrations\Version20261115200000::class),
            new Version('DoctrineMigrations\Version20261114220511'),
        ];

        usort($versions, new TimestampMigrationComparator()->compare(...));

        self::assertSame([
            'DoctrineMigrations\Version20261114220511',
            \App\Tests\Fixtures\Plugin\InpatientStay\Migrations\Version20261115200000::class,
            'DoctrineMigrations\Version20261116090000',
        ], array_map(strval(...), $versions));
    }

    #[DataProvider('equalTimestamps')]
    public function testEqualTimestampsAreOrderedByTheFullName(string $left, string $right, int $expected): void
    {
        $comparator = new TimestampMigrationComparator();

        $result = $comparator->compare(new Version($left), new Version($right));

        self::assertSame($expected, $result);
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function equalTimestamps(): iterable
    {
        yield 'core before plugin' => ['DoctrineMigrations\Version20261115200000', 'Plugin\InpatientStay\Version20261115200000', -1];
        yield 'plugin after core' => ['Plugin\InpatientStay\Version20261115200000', 'DoctrineMigrations\Version20261115200000', 1];
        yield 'same name' => ['DoctrineMigrations\Version20261115200000', 'DoctrineMigrations\Version20261115200000', 0];
    }

    public function testCoreMigrationsKeepTheirAlphabeticalOrder(): void
    {
        $names = array_map(static fn (string $file): string => 'DoctrineMigrations\\'.basename($file, '.php'), glob(\dirname(__DIR__, 5).'/migrations/Version*.php') ?: []);
        $alphabetical = $names;
        sort($alphabetical);
        $versions = array_map(static fn (string $name): Version => new Version($name), $names);

        usort($versions, new TimestampMigrationComparator()->compare(...));

        self::assertNotEmpty($names);
        self::assertSame($alphabetical, array_map(strval(...), $versions));
    }

    public function testANameWithoutTimestampIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Migration "DoctrineMigrations\AddUsers" must be named');

        new TimestampMigrationComparator()->compare(new Version('DoctrineMigrations\AddUsers'), new Version('DoctrineMigrations\Version20261115200000'));
    }
}
