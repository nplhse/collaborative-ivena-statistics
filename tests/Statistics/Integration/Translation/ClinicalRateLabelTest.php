<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Translation;

use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Resus" is the resuscitation room, not CPR (#3099).
 */
final class ClinicalRateLabelTest extends KernelTestCase
{
    #[DataProvider('rateProvider')]
    public function testRateNamesItsClinicalFeature(AnalysisMetricKey $metric, string $german, string $english): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $key = 'stats.analysis_explorer.metric.'.$metric->value;

        self::assertSame($german, $translator->trans($key, [], 'statistics', 'de'));
        self::assertSame($english, $translator->trans($key, [], 'statistics', 'en'));
    }

    /**
     * @return iterable<string, array{AnalysisMetricKey, string, string}>
     */
    public static function rateProvider(): iterable
    {
        yield 'resuscitation room' => [AnalysisMetricKey::ResusRate, 'Schockraumrate', 'Resuscitation room rate'];
        yield 'shock' => [AnalysisMetricKey::ShockRate, 'Schockrate', 'Shock rate'];
    }
}
