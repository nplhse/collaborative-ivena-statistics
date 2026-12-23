<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Domain\DTO;

use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Exception\InvalidExplorerConfigException;
use PHPUnit\Framework\TestCase;

final class AnalysisAxisRefTest extends TestCase
{
    public function testTimeTotalUsesTheAllocationTotalRegistryKey(): void
    {
        $axis = AnalysisAxisRef::time(AnalysisDimensionGrain::Total);

        self::assertSame('allocation_total', $axis->toRegistryKey());
    }

    public function testFromStateArrayRejectsUnknownDimensionsAndGrains(): void
    {
        try {
            AnalysisAxisRef::fromStateArray(['dimension' => '']);
            self::fail('An empty dimension must fail.');
        } catch (InvalidExplorerConfigException) {
        }

        try {
            AnalysisAxisRef::fromStateArray(['dimension' => 'not_a_dimension']);
            self::fail('An unknown dimension must fail.');
        } catch (InvalidExplorerConfigException) {
        }

        $this->expectException(InvalidExplorerConfigException::class);
        AnalysisAxisRef::fromStateArray([
            'dimension' => AnalysisDimensionKey::Time->value,
            'grain' => 'not_a_grain',
        ]);
    }

    public function testFromStateArrayAcceptsAPluginKey(): void
    {
        self::assertSame('ed_visit.linkage', AnalysisAxisRef::fromStateArray(['dimension' => 'ed_visit.linkage'])->dimensionKey);
    }

    public function testOnlyCoreKeysAndPluginKeysAreDimensionKeys(): void
    {
        self::assertTrue(AnalysisAxisRef::isDimensionKey('gender'));
        self::assertTrue(AnalysisAxisRef::isDimensionKey('inpatient_stay.length_of_stay_class'));
        self::assertFalse(AnalysisAxisRef::isDimensionKey('not_a_dimension'));
        self::assertFalse(AnalysisAxisRef::isDimensionKey('ed_visit.waiting.time'));
        self::assertFalse(AnalysisAxisRef::isDimensionKey('Ed_visit.linkage'));
        self::assertFalse(AnalysisAxisRef::isDimensionKey('ed_visit.'));
    }
}
