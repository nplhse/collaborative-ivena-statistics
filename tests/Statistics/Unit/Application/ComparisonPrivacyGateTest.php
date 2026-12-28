<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application;

use App\Statistics\Application\ComparisonPrivacyGate;
use App\Statistics\Application\Contract\CasesPerHospitalReaderInterface;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\Insights\InsightPopulationFilter;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;

/**
 * ADR 058: a result in a narrower scope is also withheld when "all assignments minus the scope" fails the comparison
 * rule (at least 3 hospitals, at least 2 of them foreign, no foreign hospital above 85 % of the foreign cases).
 */
final class ComparisonPrivacyGateTest extends TestCase
{
    private const array SCOPE = [1 => 10, 2 => 10, 3 => 10];

    /** @return iterable<string, array{array<int, int>, list<int>, bool}> */
    public static function remainders(): iterable
    {
        yield 'empty remainder' => [[], [], false];
        yield 'one foreign hospital' => [[4 => 5], [], true];
        yield 'three foreign hospitals' => [[4 => 5, 5 => 5, 6 => 5], [], false];
        yield 'one foreign hospital holds 90 %' => [[4 => 90, 5 => 5, 6 => 5], [], true];
        yield 'own hospital counts as contributing, not as foreign' => [[4 => 5, 5 => 5, 6 => 5], [4], false];
        yield 'own hospital and one foreign hospital' => [[4 => 5, 5 => 5], [4], true];
    }

    /**
     * @param array<int, int> $remainder
     * @param list<int>       $own
     */
    #[DataProvider('remainders')]
    public function testChecksTheRemainderAgainstAllAssignments(array $remainder, array $own, bool $withheld): void
    {
        $gate = $this->gate($this->withAll(self::SCOPE, $remainder), $own);

        self::assertSame($withheld, $gate->isWithheld(new User(), $this->dispatchArea(), $this->period()));
    }

    public function testResultThatFailsTheRuleItselfIsWithheld(): void
    {
        $gate = $this->gate($this->withAll([1 => 10, 2 => 10], [3 => 5, 4 => 5, 5 => 5]));

        self::assertTrue($gate->isWithheld(new User(), $this->dispatchArea(), $this->period()));
    }

    public function testResultOfOwnHospitalsOnlyIsShownWhateverTheRemainder(): void
    {
        $gate = $this->gate($this->withAll([1 => 10], [2 => 5]), [1]);

        self::assertFalse($gate->isWithheld(new User(), new StatisticsScopeCriteria([1]), $this->period()));
    }

    public function testHospitalWithMoreCasesInTheScopeThanInAllAssignmentsWithholdsAndLogs(): void
    {
        $logger = new BufferingLogger();
        $cases = [1 => ['scope' => 10, 'all' => 9], 2 => ['scope' => 10, 'all' => 10], 3 => ['scope' => 10, 'all' => 10]];
        $gate = $this->gate($cases, [], logger: $logger);

        self::assertTrue($gate->isWithheld(new User(), $this->dispatchArea(), $this->period()));
        $logs = $logger->cleanLogs();
        self::assertCount(1, $logs);
        self::assertSame('warning', $logs[0][0]);
    }

    public function testAllAssignmentsAreCheckedWithoutRemainder(): void
    {
        // The reader fails when the gate asks for the remainder.
        $gate = new ComparisonPrivacyGate($this->reader(self::SCOPE, null), $this->access([], false), new BufferingLogger());

        self::assertFalse($gate->isWithheld(new User(), StatisticsScopeCriteria::public(), $this->period()));
    }

    public function testAdministratorsAreExempt(): void
    {
        $gate = $this->gate($this->withAll(self::SCOPE, [4 => 5]), [], admin: true);

        self::assertFalse($gate->isWithheld(new User(), $this->dispatchArea(), $this->period()));
    }

    public function testCohortAndHospitalSetsAreNarrowerScopesToo(): void
    {
        $gate = $this->gate($this->withAll(self::SCOPE, [4 => 5]));

        self::assertTrue($gate->isWithheld(null, new StatisticsScopeCriteria([1, 2, 3], locationCodes: [1], tierCodes: [1]), $this->period()));
        self::assertTrue($gate->isWithheld(null, new StatisticsScopeCriteria([1, 2, 3]), $this->period()));
    }

    public function testResetMakesTheGateReadTheCasesAgain(): void
    {
        $reader = self::createStub(CasesPerHospitalReaderInterface::class);
        $reader->method('fetch')->willReturnOnConsecutiveCalls(self::SCOPE, [1 => 10]);
        $gate = new ComparisonPrivacyGate($reader, $this->access([], false), new BufferingLogger());
        self::assertFalse($gate->isWithheld(null, StatisticsScopeCriteria::public(), $this->period()));

        $gate->reset();

        self::assertTrue($gate->isWithheld(null, StatisticsScopeCriteria::public(), $this->period()));
    }

    /**
     * @param array<int, int> $scope
     * @param array<int, int> $remainder
     *
     * @return array<int, array{scope: int, all: int}>
     */
    private function withAll(array $scope, array $remainder): array
    {
        $cases = [];
        foreach ($scope + $remainder as $hospitalId => $count) {
            $inScope = $scope[$hospitalId] ?? 0;
            $cases[$hospitalId] = ['scope' => $inScope, 'all' => $inScope + ($remainder[$hospitalId] ?? 0)];
        }

        return $cases;
    }

    /**
     * @param array<int, array{scope: int, all: int}> $cases
     * @param list<int>                               $own
     */
    private function gate(array $cases, array $own = [], bool $admin = false, ?BufferingLogger $logger = null): ComparisonPrivacyGate
    {
        $inScope = array_filter(array_map(static fn (array $counts): int => $counts['scope'], $cases));

        return new ComparisonPrivacyGate($this->reader($inScope, $cases), $this->access($own, $admin), $logger ?? new BufferingLogger());
    }

    /**
     * @param list<int> $own
     */
    private function access(array $own, bool $admin): HospitalAccessInterface
    {
        $access = self::createStub(HospitalAccessInterface::class);
        $access->method('isAdminHospitalScopeUser')->willReturn($admin);
        $access->method('accessibleHospitalIds')->willReturn($own);

        return $access;
    }

    /**
     * @param array<int, int>                              $scope
     * @param array<int, array{scope: int, all: int}>|null $withAll null: the remainder must not be read
     */
    private function reader(array $scope, ?array $withAll): CasesPerHospitalReaderInterface
    {
        return new readonly class($scope, $withAll) implements CasesPerHospitalReaderInterface {
            /**
             * @param array<int, int>                              $scope
             * @param array<int, array{scope: int, all: int}>|null $withAll
             */
            public function __construct(private array $scope, private ?array $withAll)
            {
            }

            public function fetch(StatisticsScopeCriteria $scope, StatisticsPeriodBounds $period, ?StatisticsDrawerFilter $drawer = null, ?InsightPopulationFilter $population = null, ?string $requiredColumn = null): array
            {
                return $this->scope;
            }

            public function fetchWithAllAssignments(StatisticsScopeCriteria $scope, StatisticsPeriodBounds $period, ?StatisticsDrawerFilter $drawer = null, ?InsightPopulationFilter $population = null, ?string $requiredColumn = null): array
            {
                return $this->withAll ?? throw new \LogicException('The remainder must not be read.');
            }
        };
    }

    private function dispatchArea(): StatisticsScopeCriteria
    {
        return new StatisticsScopeCriteria(null, dispatchAreaId: 7);
    }

    private function period(): StatisticsPeriodBounds
    {
        return new StatisticsPeriodBounds(new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2025-01-01'));
    }
}
