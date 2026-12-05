<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\Cohort;

use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Statistics\Application\Cohort\HospitalCohortKey;
use App\Statistics\Application\Cohort\HospitalCohortLabelResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class HospitalCohortLabelResolverTest extends TestCase
{
    /**
     * @return iterable<string, array{HospitalLocation, HospitalTier, ?string, string}>
     */
    public static function cohorts(): iterable
    {
        yield 'urban, full' => [HospitalLocation::URBAN, HospitalTier::FULL, null, 'Urban · Full'];
        yield 'mixed, extended' => [HospitalLocation::MIXED, HospitalTier::EXTENDED, null, 'Mixed · Extended'];
        yield 'rural, basic in German' => [HospitalLocation::RURAL, HospitalTier::BASIC, 'de', 'Ländlich · Grundversorgung'];
    }

    #[DataProvider('cohorts')]
    public function testLabelJoinsTheTranslatedLocationAndTier(
        HospitalLocation $location,
        HospitalTier $tier,
        ?string $locale,
        string $expected,
    ): void {
        $label = new HospitalCohortLabelResolver($this->translator())->label(new HospitalCohortKey($location, $tier), $locale);

        self::assertSame($expected, $label);
    }

    private function translator(): TranslatorInterface
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnMap([
            ['stats.filter.cohort.location.Urban', [], 'statistics', null, 'Urban'],
            ['stats.filter.cohort.location.Mixed', [], 'statistics', null, 'Mixed'],
            ['stats.filter.cohort.location.Rural', [], 'statistics', 'de', 'Ländlich'],
            ['stats.filter.cohort.tier.Full', [], 'statistics', null, 'Full'],
            ['stats.filter.cohort.tier.Extended', [], 'statistics', null, 'Extended'],
            ['stats.filter.cohort.tier.Basic', [], 'statistics', 'de', 'Grundversorgung'],
            ['stats.filter.cohort.label', ['location' => 'Urban', 'tier' => 'Full'], 'statistics', null, 'Urban · Full'],
            ['stats.filter.cohort.label', ['location' => 'Mixed', 'tier' => 'Extended'], 'statistics', null, 'Mixed · Extended'],
            ['stats.filter.cohort.label', ['location' => 'Ländlich', 'tier' => 'Grundversorgung'], 'statistics', 'de', 'Ländlich · Grundversorgung'],
        ]);

        return $translator;
    }
}
