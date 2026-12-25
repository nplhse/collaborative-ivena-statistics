<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Twig;

use App\Statistics\Application\SummarizedReport\TransportTimeProfile\Dto\TransportTimeProfileCell;
use App\Statistics\Application\SummarizedReport\TransportTimeProfile\Dto\TransportTimeProfileMatrixRow;
use App\Statistics\Application\SummarizedReport\TransportTimeProfile\Dto\TransportTimeProfileMatrixSection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * Hidden cells of the transport time profile on phones (#3181) and on paper (#3189).
 */
final class TransportTimeProfileTableTemplateTest extends KernelTestCase
{
    private const string NOTE = '[data-testid="stats-ttp-abbreviations"]';

    public function testAHiddenCellIsShortenedAndExplainedOnPhonesAndPaper(): void
    {
        $table = $this->render('< 3 hospitals');

        self::assertSame('< 3 hospitals', $table->filter('td .d-none.d-md-inline.d-print-none')->text());
        self::assertSame("<\u{a0}3 hosp.", $table->filter('td .d-md-none.d-print-inline')->text());
        self::assertCount(1, $table->filter('.d-md-none.d-print-block'.self::NOTE));
    }

    public function testATextWithoutShortFormNeedsNoExplanation(): void
    {
        $table = $this->render('< 10');

        self::assertSame('< 10', $table->filter('td')->text());
        self::assertCount(0, $table->filter(self::NOTE));
    }

    private function render(string $suppressionLabel): Crawler
    {
        $cell = new TransportTimeProfileCell(bucketN: 0, smallSample: false, suppressionLabel: $suppressionLabel);

        return new Crawler(self::getContainer()->get(Environment::class)->render('@Statistics/reports/types/_transport_time_profile_table.html.twig', [
            'report' => ['bucketLabels' => ['under_10' => 'Under 10 min']],
            'sections' => [new TransportTimeProfileMatrixSection('volume', 'stats.reports.transport_time_profile.matrix.title', [
                new TransportTimeProfileMatrixRow('cases', 'Cases', 'count', ['under_10' => $cell]),
            ])],
        ]));
    }
}
