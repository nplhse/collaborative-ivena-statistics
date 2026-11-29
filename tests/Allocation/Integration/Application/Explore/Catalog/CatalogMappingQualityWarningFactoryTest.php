<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Application\Explore\Catalog;

use App\Allocation\Application\DTO\CatalogQualityWarning;
use App\Allocation\Application\Explore\Catalog\CatalogMappingQualityWarningFactory;
use App\Allocation\Domain\Enum\IndicationRawReviewHealthCheckSeverity;
use App\Allocation\Domain\Enum\IndicationRawReviewStatus;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class CatalogMappingQualityWarningFactoryTest extends KernelTestCase
{
    use Factories;

    public function testABrokenMappingBecomesOneWarningPerFailedCheck(): void
    {
        self::bootKernel();
        // A proposed target awaiting approval: target set without "matched" and without first matcher.
        IndicationRawFactory::createOne([
            'target' => IndicationNormalizedFactory::createOne(['name' => 'Herzinfarkt']),
            'reviewStatus' => IndicationRawReviewStatus::NeedsReview,
        ]);

        $warnings = $this->factory()->create();

        self::assertEquals([
            new CatalogQualityWarning(
                id: 'target_not_matched',
                labelKey: 'catalog.quality.check.target_not_matched',
                count: 1,
                severity: IndicationRawReviewHealthCheckSeverity::Fail,
                hintKey: 'catalog.quality.hint.target_not_matched',
                actionUrl: '/tools/indication-review',
            ),
            new CatalogQualityWarning(
                id: 'target_without_first_matcher',
                labelKey: 'catalog.quality.check.target_without_first_matcher',
                count: 1,
                severity: IndicationRawReviewHealthCheckSeverity::Warn,
                hintKey: 'catalog.quality.hint.target_without_first_matcher',
                actionUrl: '/tools/indication-review',
            ),
        ], $warnings);
    }

    public function testConsistentMappingsHaveNoWarnings(): void
    {
        self::bootKernel();
        IndicationRawFactory::createOne(['reviewStatus' => IndicationRawReviewStatus::Unreviewed]);

        self::assertSame([], $this->factory()->create());
    }

    private function factory(): CatalogMappingQualityWarningFactory
    {
        return self::getContainer()->get(CatalogMappingQualityWarningFactory::class);
    }
}
