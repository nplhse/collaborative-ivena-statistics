<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\Explore\Catalog;

use App\Allocation\Application\Explore\Catalog\CatalogDimensionKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CatalogDimensionKeyTest extends TestCase
{
    #[DataProvider('projectionColumnProvider')]
    public function testProjectionColumnIsStable(CatalogDimensionKey $dimension, string $expectedColumn): void
    {
        $column = $dimension->projectionColumn();

        self::assertSame($expectedColumn, $column);
    }

    /**
     * @return iterable<string, array{CatalogDimensionKey, string}>
     */
    public static function projectionColumnProvider(): iterable
    {
        yield 'secondary transport' => [CatalogDimensionKey::SecondaryTransport, 'secondary_transport_id'];
        yield 'indication' => [CatalogDimensionKey::Indication, 'indication_normalized_id'];
        yield 'department' => [CatalogDimensionKey::Department, 'department_id'];
        yield 'dispatch area' => [CatalogDimensionKey::DispatchArea, 'dispatch_area_id'];
        yield 'state' => [CatalogDimensionKey::State, 'state_id'];
        yield 'hospital' => [CatalogDimensionKey::Hospital, 'hospital_id'];
    }
}
