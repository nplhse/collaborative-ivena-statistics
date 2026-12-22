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
        yield 'German' => ['de', 'Die Arztbegleitung tritt ähnlich häufig auf wie bei anderen Indikationen (20,5% vs. 21,8%).'];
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
}
