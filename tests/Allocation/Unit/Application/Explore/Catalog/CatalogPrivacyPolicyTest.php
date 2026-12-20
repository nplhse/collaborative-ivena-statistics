<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\Explore\Catalog;

use App\Allocation\Application\Explore\Catalog\CatalogPrivacyPolicy;
use App\Statistics\Application\ScopePrivacyPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * At least 10 allocations from at least 3 hospitals, and no hospital above 85 % (#1860, #2877).
 */
final class CatalogPrivacyPolicyTest extends TestCase
{
    /**
     * @return iterable<string, array{int, int, int, bool}>
     */
    public static function cells(): iterable
    {
        yield 'no allocations are not suppressed' => [0, 0, 0, false];
        yield '9 allocations are too few' => [9, 3, 3, true];
        yield '10 allocations at 3 hospitals are shown' => [10, 3, 4, false];
        yield '2 hospitals are too few' => [10, 2, 5, true];
        yield 'a hospital with exactly 85 % is allowed' => [20, 3, 17, false];
        yield 'a hospital above 85 % is suppressed' => [22, 3, 20, true];
    }

    #[DataProvider('cells')]
    public function testTheRule(int $allocations, int $hospitals, int $largestHospital, bool $suppressed): void
    {
        self::assertSame($suppressed, CatalogPrivacyPolicy::isSuppressed($allocations, $hospitals, $largestHospital));
    }

    public function testTheValuesEqualTheCellRuleOfTheStatistics(): void
    {
        self::assertSame(
            [ScopePrivacyPolicy::MIN_CASES_PER_CELL, ScopePrivacyPolicy::MIN_HOSPITALS_PER_CELL, (int) round(ScopePrivacyPolicy::MAX_FOREIGN_HOSPITAL_SHARE * 100)],
            [CatalogPrivacyPolicy::MIN_ALLOCATIONS, CatalogPrivacyPolicy::MIN_HOSPITALS, CatalogPrivacyPolicy::MAX_HOSPITAL_SHARE_PERCENT],
        );
    }
}
