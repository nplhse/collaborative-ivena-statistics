<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Unit\Pattern\Application;

use App\Allocation\Infrastructure\Faker\Provider\PzcCodes;
use App\DataFixtures\Pattern\Application\DefaultDistributionPatterns;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The default patterns as data: shares, codes and the mix of category 7. What the sampler makes of them against the
 * synthetic catalog is tested in
 * {@see \App\Tests\DataFixtures\Integration\Pattern\Application\PatternSamplerTest}.
 */
final class DefaultDistributionPatternsTest extends TestCase
{
    #[DataProvider('patterns')]
    public function testCprAndPregnancyAreRare(string $name): void
    {
        $flags = new DefaultDistributionPatterns()->get($name)->flagProbabilities();

        self::assertLessThan(0.05, $flags['is_cpr']);
        self::assertLessThan(0.05, $flags['is_pregnant']);
    }

    #[DataProvider('distributions')]
    public function testEveryDistributionHasSharesThatAddUpToOne(string $name, string $key): void
    {
        $shares = new DefaultDistributionPatterns()->get($name)->categoricalDistribution($key);

        self::assertNotSame([], $shares);
        self::assertEqualsWithDelta(1.0, array_sum($shares), 0.02);
    }

    #[DataProvider('patterns')]
    public function testEveryIndicationIsAPzcCode(string $name): void
    {
        $codes = array_column(PzcCodes::all(), 'code');

        foreach (array_keys(new DefaultDistributionPatterns()->get($name)->categoricalDistribution('indication_normalized')) as $code) {
            self::assertContains(str_pad((string) $code, 3, '0', \STR_PAD_LEFT), $codes, \sprintf('"%s" must be a PZC code', $code));
        }
    }

    public function testFullCareGetsMoreObstetricCasesThanBasicCareAndBasicCareAFew(): void
    {
        $basic = $this->obstetricShare('urban-basic');

        self::assertGreaterThan(0.0, $basic, 'basic care gets a few obstetric cases');
        self::assertGreaterThan($basic, $this->obstetricShare('urban-full'), 'full care gets more of them');
    }

    public function testAnUnknownPatternIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new DefaultDistributionPatterns()->get('unknown');
    }

    /**
     * Category 7 in the mix of basic care: urology 6.5 (711, 713, 714 1.0; 719 1.5; 715 to 718 0.5),
     * ENT 4 (731, 739 2.0) and eye 0.5 (729) of 105 weight points (94 for the other codes), so
     * 11 / 105 of the cases where a hospital offers all three departments (#910).
     */
    #[DataProvider('categorySevenShares')]
    public function testCategorySevenHasACoarseShareOfTheMix(string $prefix, float $share): void
    {
        $mix = new DefaultDistributionPatterns()->get('urban-basic')->categoricalDistribution('indication_normalized');

        self::assertEqualsWithDelta($share, array_sum(array_filter($mix, static fn (int|string $code): bool => str_starts_with((string) $code, $prefix), \ARRAY_FILTER_USE_KEY)), 0.001);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function patterns(): iterable
    {
        foreach (DefaultDistributionPatterns::names() as $name) {
            yield $name => [$name];
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function distributions(): iterable
    {
        foreach (DefaultDistributionPatterns::names() as $name) {
            foreach (['assignment', 'occasion', 'indication_normalized', 'hour_of_day'] as $key) {
                yield $name.', '.$key => [$name, $key];
            }
        }
    }

    /**
     * @return iterable<string, array{string, float}>
     */
    public static function categorySevenShares(): iterable
    {
        yield 'category 7' => ['7', 11 / 105];
        yield 'urology' => ['71', 6.5 / 105];
        yield 'ENT' => ['73', 4 / 105];
        yield 'ophthalmology' => ['72', 0.5 / 105];
    }

    private function obstetricShare(string $name): float
    {
        return array_sum(array_filter(
            new DefaultDistributionPatterns()->get($name)->categoricalDistribution('indication_normalized'),
            static fn (int|string $code): bool => \in_array(substr((string) $code, 0, 2), ['52', '53', '54'], true),
            \ARRAY_FILTER_USE_KEY,
        ));
    }
}
