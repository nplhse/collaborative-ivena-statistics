<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\AnalysisExplorer;

use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\TranslatorBagInterface;

/**
 * The explorer description names a dimension mid-sentence with `stats.analysis_explorer.dimension_inline.<key>`
 * (#2154). Each dimension needs an EN and a DE message, otherwise the description shows the raw key.
 */
final class ExplorerInlineDimensionLabelTranslationTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, AnalysisDimensionKey}>
     */
    public static function inlineDimensionLabels(): iterable
    {
        foreach (['en', 'de'] as $locale) {
            foreach (AnalysisDimensionKey::cases() as $dimensionKey) {
                yield $locale.' '.$dimensionKey->value => [$locale, $dimensionKey];
            }
        }
    }

    #[DataProvider('inlineDimensionLabels')]
    public function testInlineDimensionLabelIsTranslated(string $locale, AnalysisDimensionKey $dimensionKey): void
    {
        self::bootKernel();
        $translator = self::getContainer()->get('translator');
        self::assertInstanceOf(TranslatorBagInterface::class, $translator);

        // defines() ignores the fallback locale, so a missing DE message is not hidden by the EN one.
        self::assertTrue(
            $translator->getCatalogue($locale)->defines(
                'stats.analysis_explorer.dimension_inline.'.$dimensionKey->value,
                'statistics+intl-icu',
            ),
            sprintf('Missing "%s" inline label for dimension "%s" in the statistics domain.', $locale, $dimensionKey->value),
        );
    }
}
