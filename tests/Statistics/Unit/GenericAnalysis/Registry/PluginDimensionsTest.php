<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\GenericAnalysis\Registry;

use App\Statistics\Contract\FactSource\EncounterFactSource;
use App\Statistics\Contract\FactSource\FactBucket;
use App\Statistics\Contract\FactSource\FactDimension;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisDimension;
use App\Statistics\GenericAnalysis\Registry\PluginDimensions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;

final class PluginDimensionsTest extends TestCase
{
    public function testAFactDimensionReadsItsColumnAndKeepsOnlyItsBuckets(): void
    {
        $dimension = $this->byKey(PluginDimensions::from([$this->source('stay.stay', 'stay_facts')]), 'stay.class');

        self::assertSame('fs1.class', $dimension->column);
        self::assertSame("CASE WHEN fs1.class IN ('short', 'long') THEN fs1.class END", $dimension->selectExpression());
        self::assertSame('stay_facts', $dimension->factSource?->table);
        self::assertSame('stay', $dimension->factSource->pluginKey);
        self::assertSame(['short', 'long'], array_keys($dimension->valueLabelTranslatables));
    }

    public function testThePluginRecordGetsALinkageDimensionWithBothBuckets(): void
    {
        $dimension = $this->byKey(PluginDimensions::from([$this->source('stay.stay', 'stay_facts', pluginRecord: true)]), 'stay.linkage');

        self::assertSame("CASE WHEN fs1.encounter_id IS NULL THEN 'not_linked' ELSE 'linked' END", $dimension->selectExpression());
        self::assertSame(['linked', 'not_linked'], array_keys($dimension->valueLabelTranslatables));
    }

    public function testASourceThatIsNotThePluginRecordHasNoLinkageDimension(): void
    {
        $keys = array_map(
            static fn (AnalysisDimension $dimension): string => $dimension->key,
            PluginDimensions::from([$this->source('stay.stay', 'stay_facts')]),
        );

        self::assertSame(['stay.class'], $keys);
    }

    public function testEachSourceGetsItsOwnAliasInKeyOrder(): void
    {
        $dimensions = PluginDimensions::from([
            $this->source('stay.zeta', 'zeta_facts', dimensionKey: 'stay.zeta_class'),
            $this->source('stay.alpha', 'alpha_facts'),
        ]);

        self::assertSame('fs1', $this->byKey($dimensions, 'stay.class')->factSource?->alias);
        self::assertSame('fs2', $this->byKey($dimensions, 'stay.zeta_class')->factSource?->alias);
    }

    /**
     * @param list<AnalysisDimension> $dimensions
     */
    private function byKey(array $dimensions, string $key): AnalysisDimension
    {
        foreach ($dimensions as $dimension) {
            if ($dimension->key === $key) {
                return $dimension;
            }
        }

        self::fail(\sprintf('No dimension "%s".', $key));
    }

    private function source(string $key, string $table, bool $pluginRecord = false, string $dimensionKey = 'stay.class'): EncounterFactSource
    {
        return new EncounterFactSource(
            pluginKey: 'stay',
            key: $key,
            table: $table,
            label: new TranslatableMessage('stay'),
            dimensions: [
                new FactDimension($dimensionKey, 'class', new TranslatableMessage('class'), [
                    new FactBucket('short', new TranslatableMessage('short')),
                    new FactBucket('long', new TranslatableMessage('long')),
                ]),
            ],
            pluginRecord: $pluginRecord,
        );
    }
}
