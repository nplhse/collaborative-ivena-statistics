<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\Mapping;

use App\Statistics\Application\Mapping\StatisticsAgeGroupFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StatisticsAgeGroupFilterTest extends TestCase
{
    public function testAggregateKeys(): void
    {
        self::assertContains(StatisticsAgeGroupFilter::UNDER_18, StatisticsAgeGroupFilter::AGGREGATE_KEYS);
        self::assertContains(StatisticsAgeGroupFilter::ADULTS, StatisticsAgeGroupFilter::AGGREGATE_KEYS);
        self::assertContains(StatisticsAgeGroupFilter::OVER_65, StatisticsAgeGroupFilter::AGGREGATE_KEYS);
        self::assertContains(StatisticsAgeGroupFilter::OVER_80, StatisticsAgeGroupFilter::AGGREGATE_KEYS);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function aggregateKeys(): iterable
    {
        yield 'under 18' => [StatisticsAgeGroupFilter::UNDER_18, true];
        yield 'adults' => [StatisticsAgeGroupFilter::ADULTS, true];
        yield 'over 80' => [StatisticsAgeGroupFilter::OVER_80, true];
        yield 'age bucket' => ['30_39', false];
    }

    #[DataProvider('aggregateKeys')]
    public function testIsAggregate(string $key, bool $expected): void
    {
        $isAggregate = StatisticsAgeGroupFilter::isAggregate($key);

        self::assertSame($expected, $isAggregate);
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function sqlConditions(): iterable
    {
        yield 'under 18' => [StatisticsAgeGroupFilter::UNDER_18, 'p.age IS NOT NULL AND p.age < 18'];
        yield 'adults' => [StatisticsAgeGroupFilter::ADULTS, 'p.age IS NOT NULL AND p.age >= 18'];
        yield 'seniors' => [StatisticsAgeGroupFilter::OVER_65, 'p.age >= 65'];
        yield 'oldest old' => [StatisticsAgeGroupFilter::OVER_80, 'p.age >= 80'];
        // The age buckets are an Explorer dimension, not filter values (#1799).
        yield 'age bucket' => ['30_39', null];
        yield 'unknown bucket' => ['unknown', null];
    }

    #[DataProvider('sqlConditions')]
    public function testSqlCondition(string $key, ?string $expected): void
    {
        $condition = StatisticsAgeGroupFilter::sqlCondition('p.age', $key);

        self::assertSame($expected, $condition);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function bucketTranslationKeys(): iterable
    {
        yield 'aggregate group' => [StatisticsAgeGroupFilter::UNDER_18, 'statistics.distribution.age.under_18'];
        yield 'age bucket' => ['30_39', 'label.age_group.30_39'];
    }

    #[DataProvider('bucketTranslationKeys')]
    public function testBucketTranslationKey(string $key, string $expected): void
    {
        $translationKey = StatisticsAgeGroupFilter::bucketTranslationKey($key);

        self::assertSame($expected, $translationKey);
    }

    /**
     * Age buckets (#1799), the Explorer's unknown bucket, the pre-#1040 keys and other input are no filter values.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function knownKeys(): iterable
    {
        yield 'under_18' => ['under_18', true];
        yield 'adults' => ['adults', true];
        yield 'over_65' => ['over_65', true];
        yield 'over_80' => ['over_80', true];
        yield 'age bucket 0_17' => ['0_17', false];
        yield 'age bucket 30_39' => ['30_39', false];
        yield 'unknown bucket' => ['unknown', false];
        yield 'pre-#1040 key 0_18' => ['0_18', false];
        yield 'pre-#1040 key 19_29' => ['19_29', false];
        yield 'upper case' => ['UNDER_18', false];
        yield 'leading space' => [' adults', false];
        yield 'other input' => ['foo', false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('knownKeys')]
    public function testIsKnownAcceptsOnlyTheNamedGroups(string $key, bool $expected): void
    {
        $isKnown = StatisticsAgeGroupFilter::isKnown($key);

        self::assertSame($expected, $isKnown);
    }
}
