<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Twig;

use App\Statistics\CaseFlow\Application\DTO\CaseFlowInsight;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowInsightSeverity;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;

/**
 * #2998: the Case Flow hint badges format shares and factors like every other statistics page.
 */
final class CaseFlowInsightBadgeTemplateTest extends KernelTestCase
{
    #[\Override]
    protected function tearDown(): void
    {
        if (self::$booted) {
            self::getContainer()->get(LocaleSwitcher::class)->reset();
        }

        parent::tearDown();
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function locales(): iterable
    {
        yield 'English' => ['en', '73%', '2.0×'];
        yield 'German' => ['de', "73\u{00A0}%", '2,0×'];
    }

    #[DataProvider('locales')]
    public function testTheBadgesUseTheSharedFormatter(string $locale, string $share, string $factor): void
    {
        self::getContainer()->get(LocaleSwitcher::class)->setLocale($locale);

        $html = self::getContainer()->get(Environment::class)->render('@Statistics/case_flow/_insight_highlights.html.twig', [
            'dashboard' => ['insights' => [
                new CaseFlowInsight('predominantly_regional', CaseFlowInsightSeverity::Info, 'stats.case_flow.insight.predominantly_regional', ['share' => 73.0], 73, badgeShare: 73.0),
                new CaseFlowInsight('elevated_transport_time', CaseFlowInsightSeverity::Elevated, 'stats.case_flow.insight.elevated_transport_time', ['mean' => 40.0, 'baselineMean' => 20.0], 100, badgeFactor: 2.0),
            ]],
        ]);

        self::assertStringContainsString('data-testid="stats-case-flow-insight-predominantly_regional">'.$share.'</span>', $html);
        self::assertStringContainsString('data-testid="stats-case-flow-insight-elevated_transport_time">'.$factor.'</span>', $html);
    }
}
