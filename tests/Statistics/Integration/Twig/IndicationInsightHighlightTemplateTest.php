<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Twig;

use App\Statistics\Application\IndicationDashboard\DTO\IndicationInsight;
use App\Statistics\Application\IndicationDashboard\DTO\IndicationInsightSeverity;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;

/**
 * #3031: the neutral physician hint of the insight pages shows a sentence, not its translation key.
 * #2998: factors are rounded; a neutral hint shows no factor.
 */
final class IndicationInsightHighlightTemplateTest extends KernelTestCase
{
    #[\Override]
    protected function tearDown(): void
    {
        if (self::$booted) {
            self::getContainer()->get(LocaleSwitcher::class)->reset();
        }

        parent::tearDown();
    }

    /** @return iterable<string, array{string, string}> */
    public static function locales(): iterable
    {
        yield 'English' => ['en', 'Physician escort occurs about as often as for other indications (20.5% vs. 21.8%).'];
        // #2998: German shares in sentences have a non-breaking space before the percent sign.
        yield 'German' => ['de', "Die Arztbegleitung tritt ähnlich häufig auf wie bei anderen Indikationen (20,5\u{00A0}% vs. 21,8\u{00A0}%)."];
    }

    #[DataProvider('locales')]
    public function testTheNeutralPhysicianHintIsTranslated(string $locale, string $sentence): void
    {
        self::getContainer()->get(LocaleSwitcher::class)->setLocale($locale);
        $insight = new IndicationInsight('physician_neutral', IndicationInsightSeverity::Neutral, 'stats.indication.insight.physician_neutral', 0.94, 20.5, 21.8, 50);

        $html = self::getContainer()->get(Environment::class)->render('@Statistics/indication_dashboard/_insight_highlight.html.twig', [
            'dashboard' => ['insights' => [$insight]],
        ]);

        self::assertStringContainsString($sentence, $html);
        self::assertStringNotContainsString('stats.indication.insight', $html);
    }

    public function testOnlyAHintWithADifferenceShowsItsFactor(): void
    {
        self::getContainer()->get(LocaleSwitcher::class)->setLocale('de');
        $html = self::getContainer()->get(Environment::class)->render('@Statistics/indication_dashboard/_insight_highlight.html.twig', [
            'dashboard' => ['insights' => [
                new IndicationInsight('cathlab', IndicationInsightSeverity::Elevated, 'stats.indication.insight.cathlab', 1.84, 12.4, 6.9, 90),
                new IndicationInsight('physician_neutral', IndicationInsightSeverity::Neutral, 'stats.indication.insight.physician_neutral', 0.93958866969248, 20.5, 21.8, 50),
            ]],
        ]);

        // #2998: the factor is rounded, and a neutral hint has no factor badge.
        self::assertStringContainsString('1,8×', $html);
        self::assertStringNotContainsString('stats-indication-insight-physician_neutral', $html);
        self::assertStringNotContainsString('0,9', $html);
    }

    public function testAShareInASentenceDropsAZeroDecimalAndYearsStayNumbers(): void
    {
        self::getContainer()->get(LocaleSwitcher::class)->setLocale('de');
        $html = self::getContainer()->get(Environment::class)->render('@Statistics/indication_dashboard/_insight_highlight.html.twig', [
            'dashboard' => ['insights' => [
                new IndicationInsight('cathlab', IndicationInsightSeverity::Elevated, 'stats.indication.insight.cathlab', 2.0, 12.0, 6.0, 90),
                new IndicationInsight('age_old', IndicationInsightSeverity::Elevated, 'stats.indication.insight.age_old', 1.2, 78.0, 65.0, 80),
            ]],
        ]);

        // #2998: 12.0 % reads "12 %"; the median ages are years, not shares.
        self::assertStringContainsString("(12\u{00A0}% vs. 6\u{00A0}%)", $html);
        self::assertStringContainsString('(78 vs. 65 Jahre)', $html);
    }
}
