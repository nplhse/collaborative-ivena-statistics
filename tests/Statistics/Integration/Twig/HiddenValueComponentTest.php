<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Twig;

use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\TwigComponent\Test\InteractsWithTwigComponents;

/** The symbol for a hidden value of a table (#3329). */
final class HiddenValueComponentTest extends KernelTestCase
{
    use InteractsWithTwigComponents;

    private const string SYMBOL = '[data-testid="stats-hidden-value"]';

    #[TestWith([CellSuppressionReason::Cases, 'This value comes from fewer than 10 cases and is therefore not shown.', '< 10'])]
    #[TestWith([CellSuppressionReason::Hospitals, 'This value comes from fewer than 3 hospitals and is therefore not shown.', '< 3 hospitals'])]
    #[TestWith([CellSuppressionReason::LocationMeasures, 'This value comes from fewer than 10 hospitals and is therefore not shown.', '< 10 hospitals'])]
    #[TestWith([CellSuppressionReason::Complementary, 'This value is not shown because another protected value could be worked out from it.', 'hidden'])]
    public function testAHiddenValueIsASymbolWithItsReasonAndATextOnPaper(CellSuppressionReason $reason, string $explanation, string $textOnPaper): void
    {
        $crawler = $this->render(['text' => self::getContainer()->get(CellSuppressionLabel::class)->label($reason)]);

        self::assertSame($explanation, $crawler->filter(self::SYMBOL)->attr('title'));
        self::assertSame($explanation, $crawler->filter(self::SYMBOL)->attr('aria-label'));
        self::assertSame($textOnPaper, $crawler->filter('.d-none.d-print-inline')->text());
    }

    public function testAnOrdinaryValueIsShownAsItIs(): void
    {
        $crawler = $this->render(['text' => '1,234', 'printText' => '—']);

        self::assertSame('1,234', $crawler->text());
        self::assertCount(0, $crawler->filter(self::SYMBOL));
    }

    public function testAShareColumnKeepsItsDashOnPaper(): void
    {
        self::assertSame('—', $this->render(['text' => '< 10', 'printText' => '—'])->text());
    }

    /**
     * @param array<string, mixed> $props
     */
    private function render(array $props): Crawler
    {
        return new Crawler('<body>'.$this->renderTwigComponent('Statistics:HiddenValue', $props).'</body>');
    }
}
