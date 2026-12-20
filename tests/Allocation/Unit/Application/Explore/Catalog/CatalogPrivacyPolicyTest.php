<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\Explore\Catalog;

use App\Allocation\Application\Explore\Catalog\CatalogPrivacyPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * At least 5 allocations from at least 3 hospitals, and no hospital above 85 % (#1860).
 */
final class CatalogPrivacyPolicyTest extends TestCase
{
    /**
     * @return iterable<string, array{int, int, int, bool}>
     */
    public static function cells(): iterable
    {
        yield 'no allocations are not suppressed' => [0, 0, 0, false];
        yield '4 allocations are too few' => [4, 3, 2, true];
        yield '5 allocations at 3 hospitals are shown' => [5, 3, 2, false];
        yield '2 hospitals are too few' => [10, 2, 5, true];
        yield 'a hospital with exactly 85 % is allowed' => [20, 3, 17, false];
        yield 'a hospital above 85 % is suppressed' => [22, 3, 20, true];
    }

    #[DataProvider('cells')]
    public function testTheRule(int $allocations, int $hospitals, int $largestHospital, bool $suppressed): void
    {
        self::assertSame($suppressed, CatalogPrivacyPolicy::isSuppressed($allocations, $hospitals, $largestHospital));
    }
}
