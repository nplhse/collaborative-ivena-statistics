<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Translation;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A sentence has no tooltip, so it names the urgency level by its code and its name (#3003).
 */
final class UrgencyInsightTest extends KernelTestCase
{
    /**
     * @param array<string, float|string> $parameters
     */
    #[DataProvider('sentenceProvider')]
    public function testSentenceNamesTheUrgencyByCodeAndName(string $key, array $parameters, string $locale, string $expected): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);

        self::assertSame($expected, $translator->trans($key, $parameters, 'statistics', $locale));
    }

    /**
     * @return iterable<string, array{string, array<string, float|string>, string, string}>
     */
    public static function sentenceProvider(): iterable
    {
        $benchmark = ['ratio' => 1.5, 'primaryPercent' => '30 %', 'comparisonPercent' => '20 %'];
        yield 'benchmarking, German' => ['stats.benchmark.insight.urgency_emergency', $benchmark, 'de', 'SK1 (Notfallversorgung) ist 1,5× häufiger (30 % vs. 20 %).'];
        yield 'benchmarking, English' => ['stats.benchmark.insight.urgency_emergency', $benchmark, 'en', 'SC1 (Emergency care) is 1.5× higher (30 % vs. 20 %).'];

        $caseFlow = ['share' => '45 %', 'origin' => 'Leitstelle Muster'];
        yield 'case flow, German' => ['stats.case_flow.insight.urgency_concentration_origin', $caseFlow, 'de', 'Zuweisungen mit SK1 (Notfallversorgung) sind geografisch konzentriert: 45 % stammen aus Leitstelle Muster.'];
        yield 'case flow, English' => ['stats.case_flow.insight.urgency_concentration_origin', $caseFlow, 'en', 'Allocations with SC1 (Emergency care) are geographically concentrated: 45 % originate from Leitstelle Muster.'];
    }
}
