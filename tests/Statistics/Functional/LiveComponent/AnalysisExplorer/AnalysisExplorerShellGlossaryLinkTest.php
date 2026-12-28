<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\LiveComponent\AnalysisExplorer;

use Symfony\Component\DomCrawler\Crawler;

/**
 * The links from the rows and columns of the Analysis Explorer to the glossary (#1531).
 */
final class AnalysisExplorerShellGlossaryLinkTest extends AnalysisExplorerShellTestCase
{
    public function testTheLinksFollowTheChosenDimensions(): void
    {
        $component = $this->createShellComponent();
        $render = $component->render();
        $formName = $this->formName($render);
        self::assertSame([null, null], $this->links($render->crawler()), 'time in the rows, no column');

        $component->submitForm($this->formPayload($formName, ['rowDimension' => 'urgency', 'rowGrain' => 'total', 'columnDimension' => 'resus', 'chartType' => 'grouped_bar']))->call('applyEdit');
        $crawler = $component->render()->crawler();
        self::assertSame(['/help/glossary/urgency', '/help/glossary/clinical-indicators'], $this->links($crawler));
        self::assertSame('Urgency in the glossary (new tab)', $crawler->filter('[data-testid="stats-analysis-explorer-row-glossary"]')->attr('aria-label'));

        $component->submitForm($this->formPayload($formName, ['rowDimension' => 'gender', 'rowGrain' => 'total', 'columnDimension' => 'transport_type', 'chartType' => 'grouped_bar']))->call('applyEdit');
        self::assertSame([null, '/help/glossary/transport-type'], $this->links($component->render()->crawler()));
    }

    /**
     * @return array{?string, ?string} the targets of the row and of the column link
     */
    private function links(Crawler $crawler): array
    {
        $target = static function (string $axis) use ($crawler): ?string {
            $link = $crawler->filter(\sprintf('[data-testid="stats-analysis-explorer-%s-glossary"]', $axis));

            return 0 === $link->count() ? null : $link->attr('href');
        };

        return [$target('row'), $target('column')];
    }
}
