<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\AnalysisExplorer;

use App\Shared\Application\Locale\ShareFormatter;
use App\Statistics\AnalysisExplorer\Application\DTO\ExplorerDataBasis;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The text of the data basis line: plural forms, number formats and the share of the shared formatter.
 */
final class ExplorerDataBasisTextTest extends KernelTestCase
{
    #[DataProvider('texts')]
    public function testTheTextFollowsTheLanguage(string $locale, int $included, int $total, string $expected): void
    {
        $basis = new ExplorerDataBasis($included, $total);

        self::assertSame($expected, self::getContainer()->get(TranslatorInterface::class)->trans('stats.analysis_explorer.data_basis.text', [
            'included' => $basis->included,
            'total' => $basis->total,
            'share' => self::getContainer()->get(ShareFormatter::class)->format($basis->sharePercent(), $locale, dropZeroFraction: true),
        ], 'statistics', $locale));
    }

    /**
     * @return iterable<string, array{string, int, int, string}>
     */
    public static function texts(): iterable
    {
        yield 'de' => ['de', 3500, 10000, "3.500 von 10.000 Zuweisungen (35\u{A0}%) sind in dieser Analyse ausgewertet."];
        yield 'de, with a decimal' => ['de', 80, 120, "80 von 120 Zuweisungen (66,7\u{A0}%) sind in dieser Analyse ausgewertet."];
        yield 'de, singular' => ['de', 1, 1, "1 von 1 Zuweisung (100\u{A0}%) ist in dieser Analyse ausgewertet."];
        yield 'de, not complete' => ['de', 9999, 10000, "9.999 von 10.000 Zuweisungen (über 99,9\u{A0}%) sind in dieser Analyse ausgewertet."];
        yield 'en' => ['en', 3500, 10000, '3,500 of 10,000 allocations (35%) were included in this analysis.'];
        yield 'en, small share' => ['en', 1, 10000, '1 of 10,000 allocations (less than 0.1%) was included in this analysis.'];
    }
}
