<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\GenericAnalysis\Domain\DTO;

use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisDimension;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisDimensionType;
use App\Statistics\GenericAnalysis\Registry\DimensionRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;

final class AnalysisDimensionTest extends TestCase
{
    public function testBucketKeysSortByNumberOrText(): void
    {
        $dimension = new AnalysisDimension('hour', 'created_hour', AnalysisDimensionType::Temporal);

        self::assertSame(['2', '9', '10'], $dimension->sortBucketKeys(['10', '9', '2']));
        self::assertSame(['0_17', '18_29'], $dimension->sortBucketKeys(['18_29', '0_17']));
    }

    public function testHospitalCohortsRunFromRuralBasicToUrbanFull(): void
    {
        $dimension = new DimensionRegistry()->get('hospital_cohort');

        self::assertSame(['rural_basic', 'rural_full', 'mixed_extended', 'urban_basic'], $dimension->sortBucketKeys(['mixed_extended', 'rural_full', 'urban_basic', 'rural_basic']));
    }

    public function testBucketKeysOfAPluginDimensionKeepTheOrderOfThePlugin(): void
    {
        $dimension = new AnalysisDimension('ed.target', 'target', AnalysisDimensionType::Categorical, valueLabelTranslatables: [
            'yes' => new TranslatableMessage('Yes'),
            'no' => new TranslatableMessage('No'),
        ]);

        self::assertSame(['yes', 'no'], $dimension->sortBucketKeys(['no', 'yes']));
    }
}
