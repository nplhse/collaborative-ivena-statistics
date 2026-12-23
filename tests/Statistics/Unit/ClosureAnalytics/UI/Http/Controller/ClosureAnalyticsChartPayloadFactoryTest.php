<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\UI\Http\Controller;

use App\Shared\Application\Locale\ShareFormatter;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureHeatmapCell;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureTimeBucket;
use App\Statistics\ClosureAnalytics\UI\Http\Controller\ClosureAnalyticsChartPayloadFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Translator;

final class ClosureAnalyticsChartPayloadFactoryTest extends TestCase
{
    public function testDevelopmentChartUsesWholeHours(): void
    {
        $payload = $this->factory()->dashboard([
            new ClosureTimeBucket('2026-09', 0, 29, 29, 0, 1),
            new ClosureTimeBucket('2026-10', 0, 90, 90, 0, 1),
        ], [
            new ClosureHeatmapCell(1, 0, 0, 30),
        ]);

        self::assertSame(['2026-09', '2026-10'], $payload['timeSeries']['labels']);
        self::assertSame([0, 2], $payload['timeSeries']['closedHours']);
    }

    /**
     * #2996: null means "may not be shown" in a heatmap. A time slot without a closure is an observed 0.
     */
    public function testHeatmapSlotWithoutClosureIsZero(): void
    {
        $payload = $this->factory()->dashboard([], [new ClosureHeatmapCell(1, 1, 0, 30)]);

        self::assertSame([0, 0.5, 0], \array_slice($payload['heatmap']['matrix'][0], 0, 3));
    }

    private function factory(): ClosureAnalyticsChartPayloadFactory
    {
        $translator = new Translator('en');

        return new ClosureAnalyticsChartPayloadFactory($translator, new ShareFormatter($translator));
    }
}
