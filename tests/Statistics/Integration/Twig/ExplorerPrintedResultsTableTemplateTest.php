<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Twig;

use App\Statistics\AnalysisExplorer\Application\DTO\ExplorerResultsTableRow;
use App\Statistics\AnalysisExplorer\Application\DTO\ExplorerResultsTableViewModel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * A results table on phones (#3181) and with many columns on paper (#3148). The row label and the total are columns as well.
 */
final class ExplorerPrintedResultsTableTemplateTest extends KernelTestCase
{
    #[DataProvider('provideColumns')]
    public function testManyColumnsUseShortTextsAndTooManyColumnsAreAnnounced(int $seriesColumns, bool $shortTexts, bool $columnsMissing): void
    {
        $table = $this->render($seriesColumns, null);

        self::assertSame($shortTexts ? "<\u{a0}3 hosp." : '< 3 hospitals', $table->filter('td .d-print-inline')->first()->text());
        self::assertCount($shortTexts ? 1 : 0, $table->filter('.d-print-block[data-testid="stats-analysis-explorer-abbreviations"]'));
        self::assertCount($columnsMissing ? 1 : 0, $table->filter('[data-testid="stats-analysis-explorer-print-columns-missing"]'));
    }

    /**
     * @return iterable<string, array{int, bool, bool}>
     */
    public static function provideColumns(): iterable
    {
        yield '8 columns fit in portrait format' => [6, false, false];
        yield '9 columns need landscape format' => [7, true, false];
        yield '26 columns, weekday by hour, fit in landscape format' => [24, true, false];
        yield '27 columns can be cut off' => [25, true, true];
    }

    public function testAHiddenValueIsShortenedAndExplainedOnPhonesOnly(): void
    {
        $table = $this->render(2, null);
        $cell = $table->filter('tbody td')->first();

        self::assertSame('< 3 hospitals', $cell->filter('.d-none.d-md-inline')->text());
        self::assertSame("<\u{a0}3 hosp.", $cell->filter('.d-md-none')->text());
        self::assertCount(1, $table->filter('.d-md-none[data-testid="stats-analysis-explorer-abbreviations"]'));
    }

    public function testTheHintNamesTheCsvExportOnlyWhereThereIsOne(): void
    {
        $hint = '[data-testid="stats-analysis-explorer-print-columns-missing"]';

        self::assertStringNotContainsString('CSV', $this->render(25, null)->filter($hint)->text());
        self::assertStringContainsString('CSV', $this->render(25, '/export')->filter($hint)->text());
    }

    /**
     * A table with one row whose series values are all hidden.
     */
    private function render(int $seriesColumns, ?string $exportCsvUrl): Crawler
    {
        $labels = array_map(static fn (int $hour): string => 'h'.$hour, range(1, $seriesColumns));
        $table = new ExplorerResultsTableViewModel(
            primaryDimensionLabel: 'Weekday',
            metricColumns: [],
            rows: [new ExplorerResultsTableRow(
                bucketLabel: 'Monday',
                formattedMetricValues: [],
                seriesValues: array_fill_keys($labels, null),
                formattedSeriesValues: array_fill_keys($labels, '< 3 hospitals'),
                formattedRowTotal: '12',
            )],
            formattedTotals: [],
            hasSeries: true,
            seriesLabels: $labels,
            formattedSeriesTotals: array_fill_keys($labels, '1'),
            hasSuppressedCells: true,
        );

        return new Crawler(self::getContainer()->get(Environment::class)->render('@Statistics/analysis_explorer/_results_table_body.html.twig', [
            'table' => $table,
            'exportCsvUrl' => $exportCsvUrl,
        ]));
    }
}
