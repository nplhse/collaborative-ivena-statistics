<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\Cohort;

use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Statistics\Application\Cohort\HospitalCohortKey;
use App\Statistics\Application\Cohort\HospitalCohortResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HospitalCohortResolverTest extends TestCase
{
    public function testTheMatrixHasNineCohorts(): void
    {
        self::assertCount(9, HospitalCohortKey::all());
    }

    /**
     * @return iterable<string, array{HospitalCohortKey}>
     */
    public static function matrixKeys(): iterable
    {
        foreach (HospitalCohortKey::all() as $key) {
            yield $key->value() => [$key];
        }
    }

    #[DataProvider('matrixKeys')]
    public function testEachMatrixKeyResolvesToItsSingleLocationAndTier(HospitalCohortKey $key): void
    {
        $cohort = new HospitalCohortResolver()->resolve($key);

        self::assertSame([$key->location, $key->tier], [$cohort->key->location, $cohort->key->tier]);
        self::assertCount(1, $cohort->locationCodeValues());
        self::assertCount(1, $cohort->tierCodeValues());
    }

    public function testResolvesMixedExtendedCombination(): void
    {
        $key = new HospitalCohortKey(HospitalLocation::MIXED, HospitalTier::EXTENDED);
        $cohort = new HospitalCohortResolver()->resolve($key);

        self::assertSame('mixed_extended', $cohort->key->value());
        self::assertSame([2], $cohort->locationCodeValues());
        self::assertSame([2], $cohort->tierCodeValues());
    }

    public function testLegacyAdvancedAliasMapsToExtended(): void
    {
        $key = HospitalCohortKey::tryFrom('urban_advanced');
        self::assertNotNull($key);
        self::assertSame('urban_extended', $key->value());
    }
}
