<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application;

use App\Statistics\Application\ComparisonFilterInputFactory;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;

final class ComparisonFilterInputFactoryTest extends TestCase
{
    private ComparisonFilterInputFactory $factory;

    protected function setUp(): void
    {
        $this->factory = new ComparisonFilterInputFactory();
    }

    public function testBuildsPublicComparisonInput(): void
    {
        $primaryFilter = new StatisticsFilter(
            StatisticsFilterScope::Public,
            null,
            null,
            StatisticsFilterPeriod::Year,
            2025,
            3,
        );

        $input = $this->factory->fromQuery(
            $this->queryBag(['comparison_scope' => 'public']),
            $primaryFilter,
            'urban_basic',
        );

        self::assertSame('public', $input->scope);
        self::assertSame('year', $input->period);
        self::assertSame(2025, $input->year);
        self::assertSame(3, $input->month);
        self::assertTrue($input->hasScopeQueryParameter);
    }

    public function testBuildsStateComparisonInputFromColonSyntax(): void
    {
        $primaryFilter = new StatisticsFilter(
            StatisticsFilterScope::Public,
            null,
            null,
            StatisticsFilterPeriod::Last12Months,
        );

        $input = $this->factory->fromQuery(
            $this->queryBag(['comparison_scope' => 'state:7']),
            $primaryFilter,
            'urban_basic',
        );

        self::assertSame('state', $input->scope);
        self::assertSame('7', $input->state);
    }

    public function testBuildsDispatchAreaComparisonInputFromColonSyntax(): void
    {
        $primaryFilter = new StatisticsFilter(
            StatisticsFilterScope::Public,
            null,
            null,
            StatisticsFilterPeriod::Last12Months,
        );

        $input = $this->factory->fromQuery(
            $this->queryBag(['comparison_scope' => 'dispatch_area:11']),
            $primaryFilter,
            'urban_basic',
        );

        self::assertSame('dispatch_area', $input->scope);
        self::assertSame('11', $input->dispatchArea);
    }

    public function testFallsBackToDefaultCohortForHospitalCohortComparison(): void
    {
        $primaryFilter = new StatisticsFilter(
            StatisticsFilterScope::Public,
            null,
            null,
            StatisticsFilterPeriod::Last12Months,
        );

        $input = $this->factory->fromQuery(
            $this->queryBag(['comparison_scope' => 'hospital_cohort:rural_basic']),
            $primaryFilter,
            'urban_basic',
        );

        self::assertSame('hospital_cohort', $input->scope);
        self::assertSame('rural_basic', $input->cohort);
    }

    /**
     * @param array<string, string> $query
     */
    #[DataProvider('invalidComparisonAreas')]
    public function testInvalidAreaIsTreatedLikeAMissingOne(array $query): void
    {
        $primaryFilter = new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::Year, 2025, 3);

        $input = $this->factory->fromQuery($this->queryBag($query), $primaryFilter, 'urban_basic');

        self::assertSame('hospital_cohort', $input->scope);
        self::assertSame('urban_basic', $input->cohort);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function invalidComparisonAreas(): iterable
    {
        yield 'state with letters' => [['comparison_scope' => 'state', 'comparison_state' => '12abc']];
        yield 'state beyond the integer range' => [['comparison_scope' => 'state:99999999999']];
        yield 'dispatch area zero' => [['comparison_scope' => 'dispatch_area', 'comparison_dispatch_area' => '0']];
    }

    public function testUsesExplicitComparisonPeriodAndAnchors(): void
    {
        $primaryFilter = new StatisticsFilter(
            StatisticsFilterScope::Public,
            null,
            null,
            StatisticsFilterPeriod::Year,
            2025,
        );

        $input = $this->factory->fromQuery(
            $this->queryBag([
                'comparison_scope' => 'public',
                'comparison_period' => 'month',
                'comparison_year' => '2024',
                'comparison_month' => '2',
            ]),
            $primaryFilter,
            'urban_basic',
        );

        self::assertSame('month', $input->period);
        self::assertSame(2024, $input->year);
        self::assertSame(2, $input->month);
    }

    public function testBuildsMyHospitalsComparisonInput(): void
    {
        $primaryFilter = new StatisticsFilter(
            StatisticsFilterScope::Public,
            null,
            null,
            StatisticsFilterPeriod::Last12Months,
        );

        $input = $this->factory->fromQuery(
            $this->queryBag(['comparison_scope' => 'my_hospitals']),
            $primaryFilter,
            'urban_basic',
        );

        self::assertSame('my_hospitals', $input->scope);
        self::assertTrue($input->hasScopeQueryParameter);
    }

    public function testBuildsHospitalComparisonInputFromScopeAndHospitalQuery(): void
    {
        $primaryFilter = new StatisticsFilter(
            StatisticsFilterScope::Public,
            null,
            null,
            StatisticsFilterPeriod::Last12Months,
        );

        $input = $this->factory->fromQuery(
            $this->queryBag([
                'comparison_scope' => 'hospital',
                'comparison_hospital' => '42',
            ]),
            $primaryFilter,
            'urban_basic',
        );

        self::assertSame('hospital', $input->scope);
        self::assertSame('42', $input->hospital);
    }

    public function testBuildsHospitalComparisonInputFromColonSyntax(): void
    {
        $primaryFilter = new StatisticsFilter(
            StatisticsFilterScope::Public,
            null,
            null,
            StatisticsFilterPeriod::Last12Months,
        );

        $input = $this->factory->fromQuery(
            $this->queryBag(['comparison_scope' => 'hospital:99']),
            $primaryFilter,
            'urban_basic',
        );

        self::assertSame('hospital', $input->scope);
        self::assertSame('99', $input->hospital);
    }

    public function testBuildsPublicComparisonInputFromColonSyntax(): void
    {
        $primaryFilter = new StatisticsFilter(
            StatisticsFilterScope::Public,
            null,
            null,
            StatisticsFilterPeriod::Quarter,
            2025,
            null,
            1,
        );

        $input = $this->factory->fromQuery(
            $this->queryBag(['comparison_scope' => 'public:ignored']),
            $primaryFilter,
            'urban_basic',
        );

        self::assertSame('public', $input->scope);
        self::assertSame('quarter', $input->period);
        self::assertSame(2025, $input->year);
        self::assertSame(1, $input->quarter);
    }

    public function testInheritsPrimaryQuarterWhenComparisonQuarterMissing(): void
    {
        $primaryFilter = new StatisticsFilter(
            StatisticsFilterScope::Public,
            null,
            null,
            StatisticsFilterPeriod::Quarter,
            2025,
            null,
            3,
        );

        $input = $this->factory->fromQuery(
            $this->queryBag(['comparison_scope' => 'hospital_cohort']),
            $primaryFilter,
            'urban_basic',
        );

        self::assertSame('hospital_cohort', $input->scope);
        self::assertSame('urban_basic', $input->cohort);
        self::assertSame(3, $input->quarter);
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return InputBag<string>
     */
    private function queryBag(array $parameters): InputBag
    {
        return new Request($parameters)->query;
    }
}
