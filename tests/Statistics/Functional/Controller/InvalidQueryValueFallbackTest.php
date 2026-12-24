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
        yield 'comparison state beyond the integer range' => ['/statistics/benchmarking?scope=public&comparison_scope=state&comparison_state=99999999999'];
        yield 'comparison state in the scope value' => ['/statistics/benchmarking?scope=public&comparison_scope=state:99999999999'];
        yield 'comparison dispatch area beyond the integer range' => ['/statistics/benchmarking?scope=public&comparison_scope=dispatch_area&comparison_dispatch_area=99999999999'];
        yield 'comparison hospital beyond the integer range' => ['/statistics/benchmarking?scope=public&comparison_scope=hospital&comparison_hospital=99999999999'];
        yield 'comparison year with five digits' => ['/statistics/benchmarking?scope=public&comparison_scope=public&comparison_period=year&comparison_year=99999'];
        yield 'comparison month 13' => ['/statistics/benchmarking?scope=public&comparison_scope=public&comparison_period=month&comparison_year=2025&comparison_month=13'];
        yield 'insights subject beyond the integer range' => ['/statistics/insights/compare?subject_a_dimension=indications&subject_a_id=99999999999&subject_b_dimension=indications&subject_b_id=1'];
        yield 'insights search that is not UTF-8' => ['/statistics/insights/indications?q=%FF'];
        yield 'insights json search that is not UTF-8' => ['/statistics/insights/search?q=%FFabc'];
        yield 'insights negative page and limit' => ['/statistics/insights/indications?page=-3&limit=-5&sort=evil'];
        yield 'top list values' => ['/statistics/top-lists/top_diagnoses?period=all&page=-1&limit=1.5&per_page=abc&compare=x'];
        yield 'case flow segment beyond the integer range' => ['/statistics/case-flow?period=all&geo_segment=origin:99999999999&geo_profile=evil'];
        yield 'case flow frame segment beyond the integer range' => ['/statistics/case-flow/segment-profile?period=all&geo_segment=origin:99999999999&geo_profile=%FF'];
        yield 'monthly report values' => ['/statistics/reports/monthly?year=99999&month=13'];
        yield 'monthly report negative year' => ['/statistics/reports/monthly?year=-5&month=0'];
        yield 'explorer department beyond the integer range' => ['/statistics/analysis/explorer?scope=public&guide=distribution&row=speciality&metric=allocation_count&department=99999999999'];
        yield 'explorer indication beyond the integer range' => ['/statistics/analysis/explorer?scope=public&guide=distribution&row=speciality&metric=allocation_count&indication=99999999999&indication_group=99999999999'];
        yield 'explorer unknown codes' => ['/statistics/analysis/explorer?scope=public&guide=distribution&row=speciality&metric=allocation_count&urgency=99999&gender=99999&transport_type=99999'];
        yield 'explorer axes that are not UTF-8' => ['/statistics/analysis/explorer?scope=public&guide=%FF&row=%FF&dataSource=%FF&chartTop=%FF'];
        yield 'library values' => ['/statistics/analysis/library?scope=public&page=-1&tab=evil&origin=evil&category=evil&dimension=evil&chart=evil&grain=evil'];
        yield 'library search that is not UTF-8' => ['/statistics/analysis/library?scope=public&search=%FF&user=%FF&category=%FF'];
        yield 'assistant values' => ['/statistics/analysis/assistant?new=1&scope=evil&state=99999999999'];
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

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownSavedViews(): iterable
    {
        yield 'id beyond the integer range' => ['99999999999'];
        yield 'slug that is not UTF-8' => ['%FF'];
    }

    #[DataProvider('unknownSavedViews')]
    public function testUnknownSavedViewIsNotFound(string $view): void
    {
        $client = $this->createClientAsRoleUser();

        $client->request(Request::METHOD_GET, '/statistics/analysis/explorer/'.$view.'?scope=public');

        self::assertResponseStatusCodeSame(404);
    }

    public function testUnknownTopListShowsTheIndex(): void
    {
        $client = $this->createClientAsRoleUser();

        $client->request(Request::METHOD_GET, '/statistics/top-lists?report=No-list!&scope=public');

        $this->assertResponseRedirects('/statistics/top-lists?scope=public');
    }

    public function testUnknownReportTypeShowsTheReportList(): void
    {
        $client = $this->createClientAsRoleUser();

        $client->request(Request::METHOD_GET, '/statistics/reports?type=unknown&scope=public');

        $this->assertResponseRedirects('/statistics/reports?scope=public');
    }
}
