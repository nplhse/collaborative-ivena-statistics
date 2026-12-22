<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\FactSource;

use App\Statistics\Application\FactSource\EncounterFactSourceValidator;
use App\Statistics\Contract\FactSource\EncounterFactSource;
use App\Statistics\Contract\FactSource\FactBucket;
use App\Statistics\Contract\FactSource\FactDimension;
use App\Statistics\Contract\FactSource\FactMeasure;
use App\Statistics\Contract\StatisticsPolicy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The checks of encounter fact sources when the container is built (ADR 059, "Lifecycle, performance and validation").
 */
final class EncounterFactSourceValidatorTest extends TestCase
{
    private const string NAME = 'Encounter fact source "stay.facts" of plugin "stay" (Acme\Provider)';

    public function testAValidFactSourceHasNoProblem(): void
    {
        self::assertSame([], $this->problems($this->source()));
    }

    public function testThePluginKeyMustBelongToARegisteredPlugin(): void
    {
        self::assertSame(
            [self::NAME.': no registered plugin bundle has the key "stay".'],
            EncounterFactSourceValidator::problems(['Acme\Provider' => [$this->source()]], ['other']),
        );
    }

    public function testEveryKeyStartsWithThePluginKeyAndADot(): void
    {
        $source = $this->source(dimensions: [$this->dimension(key: 'other.class')], measures: [new FactMeasure('time', 'minutes', $this->label())]);

        self::assertSame([
            self::NAME.': the dimension key "other.class" must be "stay.<name>" with a lowercase name.',
            self::NAME.': the measure key "time" must be "stay.<name>" with a lowercase name.',
        ], $this->problems($source));
    }

    public function testAKeyIsDeclaredOnlyOnce(): void
    {
        $source = $this->source(measures: [new FactMeasure('stay.class', 'minutes', $this->label())]);

        self::assertSame(
            [self::NAME.': the measure key "stay.class" is already declared by '.self::NAME.'.'],
            $this->problems($source),
        );
    }

    public function testTheLinkageKeyIsReservedForTheCore(): void
    {
        self::assertSame(
            [self::NAME.': the dimension key "stay.linkage" is reserved for the linkage dimension the core derives from the plugin record.'],
            $this->problems($this->source(dimensions: [$this->dimension(key: 'stay.linkage')])),
        );
    }

    public function testTableAndColumnsArePlainIdentifiersAndNoColumnIsTheJoinColumn(): void
    {
        $source = $this->source(table: 'stay; DROP', dimensions: [$this->dimension(column: 'encounter_id')], measures: [new FactMeasure('stay.time', 'Minutes', $this->label())]);

        self::assertSame([
            self::NAME.': the table "stay; DROP" is not a plain identifier.',
            self::NAME.': the column "encounter_id" of "stay.class" is not a plain identifier or is the join column.',
            self::NAME.': the column "Minutes" of "stay.time" is not a plain identifier or is the join column.',
        ], $this->problems($source));
    }

    public function testBucketsExistAreUniqueAndNotReserved(): void
    {
        $source = $this->source(dimensions: [
            $this->dimension(key: 'stay.empty', buckets: []),
            $this->dimension(buckets: ['short', 'short', 'missing']),
        ]);

        self::assertSame([
            self::NAME.': the dimension "stay.empty" has no buckets.',
            self::NAME.': the dimension "stay.class" lists the bucket "short" twice.',
            self::NAME.': the bucket key "missing" of the dimension "stay.class" is invalid or reserved.',
        ], $this->problems($source));
    }

    public function testEncounterFactSourcesUseOnlyOwnHospitals(): void
    {
        self::assertSame(
            [self::NAME.': encounter fact sources support only the policy "own_hospitals".'],
            $this->problems($this->source(policy: StatisticsPolicy::Shared)),
        );
    }

    public function testAPluginHasAtMostOneRecord(): void
    {
        $second = new EncounterFactSource('stay', 'stay.other', 'stay_other', $this->label(), [], pluginRecord: true);

        self::assertSame(
            ['Plugin "stay" marks more than one encounter fact source as its record: stay.facts, stay.other.'],
            $this->problems($this->source(), $second),
        );
    }

    /**
     * @return list<string>
     */
    private function problems(EncounterFactSource ...$sources): array
    {
        return EncounterFactSourceValidator::problems(['Acme\Provider' => array_values($sources)], ['stay']);
    }

    /**
     * @param list<FactDimension>|null $dimensions
     * @param list<FactMeasure>        $measures
     */
    private function source(string $table = 'stay_facts', ?array $dimensions = null, array $measures = [], StatisticsPolicy $policy = StatisticsPolicy::OwnHospitals): EncounterFactSource
    {
        return new EncounterFactSource('stay', 'stay.facts', $table, $this->label(), $dimensions ?? [$this->dimension()], $measures, pluginRecord: true, policy: $policy);
    }

    /**
     * @param list<string> $buckets
     */
    private function dimension(string $key = 'stay.class', string $column = 'class', array $buckets = ['short', 'long']): FactDimension
    {
        return new FactDimension($key, $column, $this->label(), array_map(fn (string $bucket): FactBucket => new FactBucket($bucket, $this->label()), $buckets));
    }

    private function label(): TranslatableMessage
    {
        return new TranslatableMessage('label');
    }
}
