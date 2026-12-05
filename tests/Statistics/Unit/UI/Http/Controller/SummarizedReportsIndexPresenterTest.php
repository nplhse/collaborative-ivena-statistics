<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\UI\Http\Controller;

use App\Statistics\Application\SummarizedReport\ReportTypeInterface;
use App\Statistics\Application\SummarizedReport\ReportTypeRegistry;
use App\Statistics\UI\Http\Controller\SummarizedReportsIndexCardViewModel;
use App\Statistics\UI\Http\Controller\SummarizedReportsIndexPresenter;
use App\Statistics\UI\Http\Navigation\StatisticsNavigationUrlBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class SummarizedReportsIndexPresenterTest extends TestCase
{
    /**
     * One card per registered report type, in registry order. Each card links to its report and keeps the scope and
     * period of the index page.
     */
    public function testOneCardPerReportTypeKeepingTheQuery(): void
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(
            static fn (string $route, array $params = []): string => $route.'?'.http_build_query($params),
        );
        $presenter = new SummarizedReportsIndexPresenter(
            new ReportTypeRegistry([$this->type('monthly'), $this->type('transport_time_profile')]),
            new StatisticsNavigationUrlBuilder($urlGenerator),
        );

        $viewModel = $presenter->present(new Request(['scope' => 'hospital', 'hospital' => '7', 'period' => 'year']));

        self::assertEquals([
            new SummarizedReportsIndexCardViewModel(
                'monthly',
                'label.monthly',
                'description.monthly',
                'app_stats_reports_show?scope=hospital&hospital=7&period=year&type=monthly',
            ),
            new SummarizedReportsIndexCardViewModel(
                'transport_time_profile',
                'label.transport_time_profile',
                'description.transport_time_profile',
                'app_stats_reports_show?scope=hospital&hospital=7&period=year&type=transport_time_profile',
            ),
        ], $viewModel->cards);
    }

    private function type(string $key): ReportTypeInterface
    {
        $type = $this->createStub(ReportTypeInterface::class);
        $type->method('key')->willReturn($key);
        $type->method('labelTranslationKey')->willReturn('label.'.$key);
        $type->method('descriptionTranslationKey')->willReturn('description.'.$key);

        return $type;
    }
}
