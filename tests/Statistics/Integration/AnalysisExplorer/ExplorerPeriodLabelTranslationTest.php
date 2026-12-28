<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\AnalysisExplorer;

use App\Statistics\AnalysisExplorer\Application\AnalysisDimensionLabelResolver;
use App\Statistics\GenericAnalysis\Registry\DimensionRegistry;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * Labels of the chronological periods with the real messages (#2997).
 */
final class ExplorerPeriodLabelTranslationTest extends KernelTestCase
{
    #[TestWith(['de', 'calendar_week', '202501', 'KW 1/2025'])]
    #[TestWith(['en', 'calendar_week', '202501', 'Week 1/2025'])]
    #[TestWith(['de', 'calendar_month', '202512', 'Dez. 2025'])]
    #[TestWith(['en', 'calendar_month', '202512', 'Dec 2025'])]
    #[TestWith(['de', 'calendar_quarter', '20254', 'Q4 2025'])]
    #[TestWith(['en', 'calendar_quarter', '20254', 'Q4 2025'])]
    public function testAPeriodIsNamedWithItsYear(string $locale, string $dimension, string $bucket, string $expected): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->get(LocaleSwitcher::class)->setLocale($locale);

        self::assertSame($expected, $container->get(AnalysisDimensionLabelResolver::class)->labelFor($container->get(DimensionRegistry::class)->get($dimension), $bucket));
    }
}
