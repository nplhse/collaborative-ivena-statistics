<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\TopList;

use App\Statistics\Application\TopList\TopDepartmentsReport;
use App\Statistics\Application\TopList\TopDiagnosesReport;
use App\Statistics\Application\TopList\TopListDefinitionInterface;
use App\Statistics\Application\TopList\TopListRankedRow;
use App\Statistics\Application\TopList\TopListRanking;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * TopDiagnosesReport builds its own table, every other report uses the one of AbstractTopNTableReport (#3380).
 */
final class TopListCountFormatTest extends KernelTestCase
{
    /** @param class-string<TopListDefinitionInterface> $reportClass */
    #[TestWith([TopDiagnosesReport::class])]
    #[TestWith([TopDepartmentsReport::class])]
    public function testTheTableShowsCountsWithTheThousandsSeparatorOfTheReader(string $reportClass): void
    {
        $report = self::getContainer()->get($reportClass);
        $ranking = new TopListRanking([new TopListRankedRow('a', 'A', 3942, 8.0, 1)], 49395);

        self::getContainer()->get(LocaleSwitcher::class)->setLocale('de');
        self::assertSame('3.942', $report->toTableWidget($ranking)->payload['rows'][0][2]);

        self::getContainer()->get(LocaleSwitcher::class)->setLocale('en');
        self::assertSame('3,942', $report->toTableWidget($ranking)->payload['rows'][0][2]);
    }
}
