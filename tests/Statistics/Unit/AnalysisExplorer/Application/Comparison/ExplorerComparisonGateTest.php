<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application\Comparison;

use App\Statistics\AnalysisExplorer\Application\Comparison\ExplorerCasesPerHospitalReaderInterface;
use App\Statistics\AnalysisExplorer\Application\Comparison\ExplorerComparisonGate;
use App\Statistics\AnalysisExplorer\Domain\AnalysisQuery;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;

/**
 * ADR 058, #2836: an Analysis Explorer result in a narrower scope is also withheld when "all assignments minus the
 * scope" fails the comparison rule. The rule itself is covered by ComparisonPrivacyRuleTest.
 */
final class ExplorerComparisonGateTest extends TestCase
{
    private const array SCOPE = [1 => ['scope' => 10, 'all' => 10], 2 => ['scope' => 10, 'all' => 10], 3 => ['scope' => 10, 'all' => 10]];

    public function testRemainderWithOneForeignHospitalIsWithheld(): void
    {
        $gate = $this->gate(self::SCOPE + [4 => ['scope' => 0, 'all' => 5]]);

        self::assertTrue($gate->isWithheld($this->query($this->dispatchArea()), new User()));
    }

    public function testRemainderWithThreeForeignHospitalsIsShown(): void
    {
        $gate = $this->gate(self::SCOPE + [
            4 => ['scope' => 0, 'all' => 5],
            5 => ['scope' => 0, 'all' => 5],
            6 => ['scope' => 0, 'all' => 5],
        ]);

        self::assertFalse($gate->isWithheld($this->query($this->dispatchArea()), new User()));
    }

    public function testEmptyRemainderIsShown(): void
    {
        self::assertFalse($this->gate(self::SCOPE)->isWithheld($this->query($this->dispatchArea()), new User()));
    }

    public function testHospitalWithMoreCasesInTheScopeThanInAllAssignmentsWithholdsAndLogs(): void
    {
        $logger = new BufferingLogger();
        $gate = $this->gate([1 => ['scope' => 10, 'all' => 9]] + self::SCOPE, logger: $logger);

        self::assertTrue($gate->isWithheld($this->query($this->dispatchArea()), new User()));
        $logs = $logger->cleanLogs();
        self::assertCount(1, $logs);
        self::assertSame('warning', $logs[0][0]);
    }

    public function testResultOfOwnHospitalsOnlyIsShownWhateverTheRemainder(): void
    {
        $gate = $this->gate([1 => ['scope' => 10, 'all' => 10], 2 => ['scope' => 0, 'all' => 5]], own: [1]);

        self::assertFalse($gate->isWithheld($this->query(new StatisticsScopeCriteria([1])), new User()));
    }

    public function testAllAssignmentsAreCheckedWithoutRemainder(): void
    {
        $gate = $this->gate(null, byHospital: [1 => 10, 2 => 10, 3 => 10]);

        self::assertFalse($gate->isWithheld($this->query(StatisticsScopeCriteria::public()), new User()));
    }

    public function testHospitalsDataSourceIsCheckedWithoutRemainder(): void
    {
        $gate = $this->gate(null, byHospital: [1 => 1, 2 => 1]);

        self::assertTrue($gate->isWithheld($this->query($this->dispatchArea(), AnalysisDataSourceKey::Hospitals), new User()));
    }

    public function testAdministratorsAreExempt(): void
    {
        $gate = $this->gate(null, admin: true);

        self::assertFalse($gate->isWithheld($this->query($this->dispatchArea()), new User()));
    }

    /**
     * @param array<int, array{scope: int, all: int}>|null $withAll    null: the gate must not read the remainder
     * @param array<int, int>|null                         $byHospital null: the gate must not read the result alone
     * @param list<int>                                    $own
     */
    private function gate(?array $withAll, ?array $byHospital = null, array $own = [], bool $admin = false, ?BufferingLogger $logger = null): ExplorerComparisonGate
    {
        $reader = new readonly class($withAll, $byHospital) implements ExplorerCasesPerHospitalReaderInterface {
            /**
             * @param array<int, array{scope: int, all: int}>|null $withAll
             * @param array<int, int>|null                         $byHospital
             */
            public function __construct(private ?array $withAll, private ?array $byHospital)
            {
            }

            #[\Override]
            public function casesByHospital(AnalysisQuery $query): array
            {
                return $this->byHospital ?? throw new \LogicException('The result alone was read.');
            }

            #[\Override]
            public function casesByHospitalWithAllAssignments(AnalysisQuery $query): array
            {
                return $this->withAll ?? throw new \LogicException('The remainder was read.');
            }

            #[\Override]
            public function cells(AnalysisQuery $query): array
            {
                throw new \LogicException('The cells were read.');
            }

            #[\Override]
            public function dataBasis(AnalysisQuery $query, bool $withAllAssignments): array
            {
                throw new \LogicException('The data basis was read.');
            }
        };

        $access = self::createStub(HospitalAccessInterface::class);
        $access->method('isAdminHospitalScopeUser')->willReturn($admin);
        $access->method('accessibleHospitalIds')->willReturn($own);

        return new ExplorerComparisonGate($reader, new CellSuppressionViewer($access), $logger ?? new BufferingLogger());
    }

    private function query(StatisticsScopeCriteria $scope, AnalysisDataSourceKey $source = AnalysisDataSourceKey::Allocations): AnalysisQuery
    {
        return new AnalysisQuery(
            dataSourceKey: $source,
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            columnAxis: null,
            scopeCriteria: $scope,
            periodBounds: new StatisticsPeriodBounds(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-02-01')),
        );
    }

    private function dispatchArea(): StatisticsScopeCriteria
    {
        return new StatisticsScopeCriteria(hospitalIds: null, dispatchAreaId: 1);
    }
}
