<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\LiveComponent\AnalysisExplorer;

final class AnalysisExplorerShellBoxPlotRowsTest extends AnalysisExplorerShellTestCase
{
    public function testABoxPlotSwitchesTheTimeRowsAndTimeRowsLeaveTheBoxPlot(): void
    {
        $component = $this->createShellComponent();
        $formName = $this->formName($component->render());

        $component->submitForm($this->formPayload($formName, ['metric' => 'transport_time_distribution']), 'applyEdit');
        $query = $component->component()->appliedConfigState['query'];
        self::assertSame('transport_time_distribution', $query['visualMetric']);
        self::assertSame('urgency', $query['rows']['dimension']);
        self::assertSame(
            'A box plot cannot have time in the rows. The rows now show: Urgency.',
            trim($component->render()->crawler()->filter('[data-testid="stats-analysis-explorer-config-warning"]')->first()->text()),
        );

        $component->submitForm($this->formPayload($formName, ['metric' => 'transport_time_distribution']), 'applyEdit');
        $query = $component->component()->appliedConfigState['query'];
        self::assertSame('allocation_count', $query['visualMetric']);
        self::assertSame('time', $query['rows']['dimension']);
        self::assertNull($component->component()->configWarning);
        self::assertSame('allocation_count', $component->render()->crawler()->filter('select[name$="[metric]"] option[selected]')->attr('value'));
    }
}
