<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\UI\Http\Controller;

use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\UI\Http\Controller\StatisticsPublicScopeRedirector;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class StatisticsPublicScopeRedirectorTest extends TestCase
{
    public function testNoRedirectWhenTheFilterKeepsItsScope(): void
    {
        $filter = new StatisticsFilter(StatisticsFilterScope::Hospital, 7, null, StatisticsFilterPeriod::Year, 2026);

        self::assertNull(new StatisticsPublicScopeRedirector()->maybeRedirectPayload(new Request(['scope' => 'hospital', 'hospital' => '7']), $filter));
    }

    /**
     * #1796: the fallback keeps the period and other query values, switches to public and drops every value that
     * depends on the old scope, including the page and the geographic segment.
     */
    public function testRedirectSwitchesToPublicAndDropsScopeDependentValues(): void
    {
        $filter = new StatisticsFilter(
            StatisticsFilterScope::DispatchArea,
            null,
            null,
            StatisticsFilterPeriod::Year,
            2026,
            requiresPublicRedirect: true,
        );
        $request = new Request([
            'scope' => 'dispatch_area',
            'hospital' => '7',
            'cohort' => 'tier',
            'state' => '3',
            'dispatch_area' => '9',
            'page' => '2',
            'geo_segment' => 'origin:9',
            'geo_profile' => 'age',
            'period' => 'year',
            'year' => '2026',
            'indication' => '12',
        ]);

        self::assertSame(
            ['query' => ['scope' => 'public', 'period' => 'year', 'year' => '2026', 'indication' => '12']],
            new StatisticsPublicScopeRedirector()->maybeRedirectPayload($request, $filter),
        );
    }
}
