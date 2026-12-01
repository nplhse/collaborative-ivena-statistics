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
