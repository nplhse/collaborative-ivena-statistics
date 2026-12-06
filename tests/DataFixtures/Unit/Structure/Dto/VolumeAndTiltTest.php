<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Unit\Structure\Dto;

use App\DataFixtures\Generator\Application\HospitalProfile;
use App\DataFixtures\Pattern\Application\IndicationGroups;
use App\DataFixtures\Pattern\Application\IndicationGroupTable;
use App\DataFixtures\Pattern\Dto\DistributionPattern;
use App\DataFixtures\Structure\Dto\HospitalResources;
use App\DataFixtures\Structure\Dto\MixTilt;
use App\DataFixtures\Structure\Dto\VolumeModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VolumeAndTiltTest extends TestCase
{
    #[DataProvider('bedFactors')]
    public function testTheBedFactorFollowsTheBedsOfTheSize(VolumeModel $model, string $size, ?int $beds, float $factor): void
    {
        self::assertEqualsWithDelta($factor, $model->bedFactor($size, $beds), 0.0001);
    }

    /**
     * Category 2 (injuries) doubled, old age halved, urgency 1 doubled. Of 211 and 311 with equal weight, 2/3 of the
     * draws are injuries.
     *
     * @param \Closure(DistributionPattern): array<int|string, float> $tilt
     * @param array<int|string, float>                                $expected
     */
    #[DataProvider('tilts')]
    public function testTheTiltWeightsCategoriesAgesAndUrgency(\Closure $tilt, array $expected): void
    {
        self::assertSame($expected, $tilt(new DistributionPattern([])->withTilt(new MixTilt(categories: [2 => 2.0], oldAge: 0.5, urgent: 2.0)->toArray())));
    }

    /**
     * A pattern package brings its own indication groups (#883); the hospital profile and the derived patterns
     * must keep them.
     *
     * @param \Closure(DistributionPattern): DistributionPattern $derive
     */
    #[DataProvider('derivedPatterns')]
    public function testADerivedPatternKeepsTheIndicationGroupsOfAPackage(\Closure $derive): void
    {
        $groups = new IndicationGroupTable(['3' => IndicationGroups::forCode('3')], '3');

        self::assertSame($groups, $derive(new DistributionPattern([], $groups))->indicationGroups());
    }

    /**
     * @param \Closure(DistributionPattern, array<int|string, float>): array<int|string, float> $tilt
     * @param array<int|string, float>                                                          $table
     */
    #[DataProvider('untilted')]
    public function testWithoutTiltNothingChanges(DistributionPattern $pattern, \Closure $tilt, array $table): void
    {
        self::assertSame($table, $tilt($pattern, $table));
    }

    /**
     * @return iterable<string, array{VolumeModel, string, ?int, float}>
     */
    public static function bedFactors(): iterable
    {
        $model = new VolumeModel(['Medium' => 450], bedElasticity: 0.8, hospitalSpread: 0.2);
        yield 'the reference beds' => [$model, 'Medium', 450, 1.0];
        yield 'twice the beds: 2 ^ 0.8' => [$model, 'Medium', 900, 1.7411];
        yield 'without beds the preset rate stays' => [$model, 'Medium', null, 1.0];
        yield 'without reference beds for the size' => [$model, 'Large', 900, 1.0];
        yield 'elasticity 1: proportional' => [new VolumeModel(['Medium' => 450], 1.0, 0.0), 'Medium', 900, 2.0];
    }

    /**
     * @return iterable<string, array{\Closure(DistributionPattern): array<int|string, float>, array<int|string, float>}>
     */
    public static function tilts(): iterable
    {
        yield 'categories' => [static fn (DistributionPattern $pattern): array => $pattern->tiltIndications(['211' => 0.5, '311' => 0.5]), ['211' => 1.0, '311' => 0.5]];
        yield 'urgency' => [static fn (DistributionPattern $pattern): array => $pattern->tiltUrgency([1 => 0.2, 2 => 0.8]), [1 => 0.4, 2 => 0.8]];
        yield 'ages' => [static fn (DistributionPattern $pattern): array => $pattern->tiltAges(['18-39' => 0.15, '40-64' => 0.30, '65-99' => 0.55]), ['18-39' => 0.15, '40-64' => 0.30, '65-99' => 0.275]];
    }

    /**
     * @return iterable<string, array{\Closure(DistributionPattern): DistributionPattern}>
     */
    public static function derivedPatterns(): iterable
    {
        yield 'a hospital profile' => [static fn (DistributionPattern $pattern): DistributionPattern => new HospitalProfile('urban-basic', new HospitalResources(), 0.02, ['Geburtshilfe'], blockedIndications: ['332'], tilt: new MixTilt([2 => 2.0]))->applyTo($pattern)];
        yield 'a tilt' => [static fn (DistributionPattern $pattern): DistributionPattern => $pattern->withTilt(new MixTilt()->toArray())];
        yield 'blocked indications' => [static fn (DistributionPattern $pattern): DistributionPattern => $pattern->withoutIndications(['332'])];
    }

    /**
     * @return iterable<string, array{DistributionPattern, \Closure(DistributionPattern, array<int|string, float>): array<int|string, float>, array<int|string, float>}>
     */
    public static function untilted(): iterable
    {
        $indications = static fn (DistributionPattern $pattern, array $table): array => $pattern->tiltIndications($table);
        yield 'indications' => [new DistributionPattern([]), $indications, ['211' => 0.5, '311' => 0.5]];
        yield 'urgency' => [new DistributionPattern([]), static fn (DistributionPattern $pattern, array $table): array => $pattern->tiltUrgency($table), [1 => 0.2, 2 => 0.8]];
        yield 'ages' => [new DistributionPattern([]), static fn (DistributionPattern $pattern, array $table): array => $pattern->tiltAges($table), ['65-99' => 0.55]];
        yield 'an empty tilt' => [new DistributionPattern([])->withTilt(new MixTilt()->toArray()), $indications, ['211' => 0.5]];
    }
}
