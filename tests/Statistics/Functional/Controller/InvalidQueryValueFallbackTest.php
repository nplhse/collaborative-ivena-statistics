<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;

/**
 * #1796: an invalid filter value is dropped silently; the page shows its default, never "400 Bad Request" or an
 * error notice.
 */
final class InvalidQueryValueFallbackTest extends DashboardControllerTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidValueUrls(): iterable
    {
        yield 'comparison year' => ['/statistics/benchmarking?comparison_year=abc&comparison_month=x&comparison_quarter=1.5'];
        yield 'insights page and limit' => ['/statistics/insights/indications?page=abc&limit=x'];
        yield 'insights search limit' => ['/statistics/insights/search?q=a&limit=1.5'];
        yield 'closed department count' => ['/statistics/closed-department-assignments/rankings?closedCount=abc'];
        yield 'explorer library page' => ['/statistics/analysis/explorer?page=abc'];
        yield 'unknown state' => ['/statistics/?scope=state&state=999999'];
        yield 'unknown dispatch area' => ['/statistics/?scope=dispatch_area&dispatch_area=abc'];
        yield 'department beyond the integer range' => ['/statistics/?period=all&department=99999999999'];
        yield 'infection beyond the integer range' => ['/statistics/?period=all&infection=99999999999'];
        yield 'state beyond the integer range' => ['/statistics/?scope=state&state=99999999999'];
        yield 'hospital beyond the integer range' => ['/statistics/?scope=hospital&hospital=99999999999'];
        yield 'year with five digits' => ['/statistics/?period=year&year=99999'];
        yield 'map subject beyond the integer range' => ['/statistics/widgets/isochrone-origin-map?dimension=departments&id=99999999999'];
    }

    #[DataProvider('invalidValueUrls')]
    public function testInvalidValueFallsBackWithoutError(string $url): void
    {
        $client = $this->createClientAsRoleUser();
        $client->followRedirects();

        $client->request(Request::METHOD_GET, $url);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('.messages .alert-danger');
    }

    public function testExplorerGuideThatCannotBeOpenedShowsTheStandardAnalysisSilently(): void
    {
        $client = $this->createClientAsRoleUser();

        $client->request(Request::METHOD_GET, '/statistics/analysis/explorer?scope=public&guide=evil&row=evil&metric=evil');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="stats-analysis-explorer-config-warning"]');
        self::assertStringNotContainsString('evil', $client->getCrawler()->filter('main')->text(''));
    }

    public function testExplorerValidationTextsDoNotRepeatTheValue(): void
    {
        $translator = self::getContainer()->get(\Symfony\Contracts\Translation\TranslatorInterface::class);
        $texts = [];
        foreach (['unsupported_dimension', 'unsupported_metric', 'unsupported_chart'] as $key) {
            $texts[] = $translator->trans('stats.analysis_explorer.validation.'.$key, ['dimension' => 'evil', 'rows' => 'evil', 'metric' => 'evil', 'chart' => 'evil'], 'statistics', 'en');
        }

        self::assertSame([], array_values(array_filter($texts, static fn (string $text): bool => str_contains($text, 'evil') || str_contains($text, '{'))));
    }

    public function testArrayValueIsDroppedByARedirect(): void
    {
        $client = $this->createClientAsRoleUser();

        $client->request(Request::METHOD_GET, '/statistics/?period[]=x&scope=public');

        $this->assertResponseRedirects('/statistics/?scope=public');
    }

    public function testUnknownReportTypeShowsTheReportList(): void
    {
        $client = $this->createClientAsRoleUser();

        $client->request(Request::METHOD_GET, '/statistics/reports?type=unknown&scope=public');

        $this->assertResponseRedirects('/statistics/reports?scope=public');
    }
}
