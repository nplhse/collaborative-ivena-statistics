<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Unit\Pattern\Application;

use App\DataFixtures\Generator\Application\Catalog\GeneratorKeys;
use App\DataFixtures\Pattern\Application\DefaultDistributionPatterns;
use App\DataFixtures\Pattern\Application\DefaultPatternPackage;
use App\DataFixtures\Pattern\Application\IndicationGroups;
use App\DataFixtures\Pattern\Application\PatternSet;
use App\DataFixtures\Pattern\Package\PatternPackage;
use App\Tests\DataFixtures\Unit\Pattern\Package\PatternPackageTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The code defaults round-trip through writer, reader and validator unchanged (#883).
 */
final class DefaultPatternPackageTest extends PatternPackageTestCase
{
    public function testTheWrittenCodeDefaultsReadAsAValidPackage(): void
    {
        $result = $this->reader()->readJson($this->writer()->encode($this->defaults()));

        self::assertSame([], $result->violations);
        self::assertTrue($result->isValid());
    }

    public function testTheReadPackageHasTheSegmentsOfTheCodeDefaults(): void
    {
        self::assertSame(DefaultDistributionPatterns::names(), PatternSet::fromPackage($this->roundTrip())->segmentNames());
    }

    /**
     * Same tables in the same order.
     */
    #[DataProvider('segments')]
    public function testASegmentRoundTripsUnchanged(string $name): void
    {
        self::assertSame(PatternSet::defaults()->get($name)->distributions, PatternSet::fromPackage($this->roundTrip())->get($name)->distributions);
    }

    /**
     * Same indication groups in the same order, departments by label again.
     */
    public function testTheIndicationGroupsRoundTripUnchanged(): void
    {
        $groups = PatternSet::fromPackage($this->roundTrip())->indicationGroups();

        self::assertEquals(PatternSet::defaults()->indicationGroups(), $groups);
        self::assertSame(array_keys(IndicationGroups::all()), array_keys($groups->all()));
    }

    public function testASetRecordsTheChecksumOfItsPackage(): void
    {
        $written = $this->defaults();
        $read = $this->roundTrip();

        self::assertSame($written->meta->checksum->value, $read->meta->checksum->value);
        self::assertSame($read->meta->checksum->value, PatternSet::fromPackage($read)->source);
    }

    public function testTheCodeDefaultsAreTheirOwnSource(): void
    {
        self::assertSame(PatternSet::DEFAULTS, PatternSet::defaults()->source);
    }

    public function testTheMetaCountsAndNamesTheSourceOfThePackage(): void
    {
        $meta = $this->roundTrip()->meta;

        self::assertSame(['segments' => 3, 'indication_groups' => \count(IndicationGroups::all()), 'indications' => 53], $meta->counts);
        self::assertSame(DefaultPatternPackage::SOURCE, $meta->source);
    }

    public function testDepartmentsAreKeyedByTheGeneratorKey(): void
    {
        $package = DefaultPatternPackage::build(new \DateTimeImmutable('2026-10-01T00:00:00+00:00'));

        self::assertSame(['cardiology' => 1.0], $package->indicationGroups['332']->departments, 'STEMI');
        self::assertArrayHasKey('stroke-unit', $package->indicationGroups['42']->departments, 'stroke');
        foreach ($package->indicationGroups as $prefix => $group) {
            foreach (array_keys($group->departments) as $department) {
                self::assertArrayHasKey($department, GeneratorKeys::DEPARTMENTS, sprintf('group %s', $prefix));
            }
        }
    }

    public function testTheSamePackageGivesTheSameBytes(): void
    {
        $build = fn (): string => $this->writer()->encode($this->writer()->seal(DefaultPatternPackage::build(new \DateTimeImmutable('2026-10-01T00:00:00+00:00'))));

        self::assertSame($build(), $build());
        self::assertStringEndsWith("}\n", $build());
        self::assertStringContainsString('"hours": {', $build(), 'hours are an object, not a list');
    }

    public function testTheChecksumIgnoresTheDateOfThePackage(): void
    {
        self::assertSame($this->defaults()->meta->checksum->value, $this->defaults('2026-11-01')->meta->checksum->value);
    }

    /**
     * Compact JSON and whole numbers written without fraction read as the same package.
     */
    public function testTheChecksumIgnoresTheLayout(): void
    {
        $compact = str_replace('"present": 1.0', '"present": 1', $this->encode($this->defaultsData(), false));

        self::assertTrue($this->reader()->readJson($compact)->isValid());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function segments(): iterable
    {
        foreach (DefaultDistributionPatterns::names() as $name) {
            yield $name => [$name];
        }
    }

    /**
     * The sealed package of the code defaults, built on a day.
     */
    private function defaults(string $day = '2026-10-01'): PatternPackage
    {
        return $this->writer()->seal(DefaultPatternPackage::build(new \DateTimeImmutable($day.'T00:00:00+00:00')));
    }

    /**
     * The code defaults, written and read back.
     */
    private function roundTrip(): PatternPackage
    {
        $result = $this->reader()->readJson($this->writer()->encode($this->defaults()));
        self::assertInstanceOf(PatternPackage::class, $result->package);

        return $result->package;
    }
}
