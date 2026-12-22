<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Application\ExplorerPluginDimensions;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\Contract\PluginAggregateAccessInterface;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\FactSource\EncounterFactSourceRegistry;
use App\Statistics\Contract\FactSource\EncounterFactSource;
use App\Statistics\Contract\FactSource\EncounterFactSourceProviderInterface;
use App\Statistics\Contract\FactSource\FactBucket;
use App\Statistics\Contract\FactSource\FactDimension;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisDimension;
use App\Tests\Statistics\Support\ExplorerDimensionLabelTestSupport;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;

final class ExplorerPluginDimensionsTest extends TestCase
{
    use ExplorerDimensionLabelTestSupport;

    public function testMyHospitalsOffersThePluginWhenEveryHospitalAllowsIt(): void
    {
        $access = $this->createMock(PluginAggregateAccessInterface::class);
        $access->expects($this->once())->method('canViewAggregates')->with(self::isInstanceOf(User::class), 'stay', [3, 4])->willReturn(true);

        $keys = $this->keys($this->dimensions($access)->allowedFor(new User(), $this->filter(StatisticsFilterScope::MyHospitals)));

        self::assertSame(['stay.class', 'stay.linkage'], $keys);
    }

    public function testThePluginIsNotOfferedWithoutItsGrant(): void
    {
        $access = $this->createStub(PluginAggregateAccessInterface::class);
        $access->method('canViewAggregates')->willReturn(false);

        self::assertSame([], $this->dimensions($access)->allowedFor(new User(), $this->filter(StatisticsFilterScope::MyHospitals)));
    }

    public function testOneOwnHospitalIsChecked(): void
    {
        $access = $this->createMock(PluginAggregateAccessInterface::class);
        $access->expects($this->once())->method('canViewAggregates')->with(self::anything(), 'stay', [3])->willReturn(true);

        $keys = $this->keys($this->dimensions($access)->allowedFor(new User(), $this->filter(StatisticsFilterScope::Hospital, 3)));

        self::assertSame(['stay.class', 'stay.linkage'], $keys);
    }

    public function testAHospitalTheUserMayNotSelectChecksAnEmptyList(): void
    {
        $access = $this->createMock(PluginAggregateAccessInterface::class);
        $access->expects($this->once())->method('canViewAggregates')->with(self::anything(), 'stay', [])->willReturn(false);

        self::assertSame([], $this->dimensions($access)->allowedFor(new User(), $this->filter(StatisticsFilterScope::Hospital, 9)));
    }

    /**
     * @return iterable<string, array{StatisticsFilterScope}>
     */
    public static function scopesBeyondOwnHospitals(): iterable
    {
        yield 'public' => [StatisticsFilterScope::Public];
        yield 'state' => [StatisticsFilterScope::State];
        yield 'dispatch area' => [StatisticsFilterScope::DispatchArea];
        yield 'hospital cohort' => [StatisticsFilterScope::HospitalCohort];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('scopesBeyondOwnHospitals')]
    public function testAScopeBeyondTheOwnHospitalsChecksAnEmptyList(StatisticsFilterScope $scope): void
    {
        $access = $this->createMock(PluginAggregateAccessInterface::class);
        $access->expects($this->once())->method('canViewAggregates')->with(self::anything(), 'stay', [])->willReturn(false);

        self::assertSame([], $this->dimensions($access)->allowedFor(new User(), $this->filter($scope)));
    }

    public function testAnonymousVisitorsGetNoPluginDimension(): void
    {
        $access = $this->createMock(PluginAggregateAccessInterface::class);
        $access->expects($this->never())->method('canViewAggregates');

        self::assertSame([], $this->dimensions($access)->allowedFor(null, $this->filter(StatisticsFilterScope::MyHospitals)));
    }

    public function testTheGroupIsNamedAfterThePluginRecord(): void
    {
        $dimensions = $this->dimensions($this->createStub(PluginAggregateAccessInterface::class));

        self::assertEquals(new TranslatableMessage('Stay record'), $dimensions->groupLabel('stay.class'));
        self::assertEquals(new TranslatableMessage('Stay record'), $dimensions->groupLabel('stay.linkage'));
        self::assertNull($dimensions->groupLabel('gender'));
        self::assertNull($dimensions->label('gender'));
        self::assertEquals(new TranslatableMessage('Length of stay'), $dimensions->label('stay.class'));
    }

    private function dimensions(PluginAggregateAccessInterface $access): ExplorerPluginDimensions
    {
        $hospitalAccess = $this->createStub(HospitalAccessInterface::class);
        $hospitalAccess->method('canUseMyHospitalsScope')->willReturn(true);
        $hospitalAccess->method('accessibleHospitalIds')->willReturn([3, 4]);
        $hospitalAccess->method('canSelectHospitalScope')->willReturnCallback(static fn (User $user, int $hospitalId): bool => \in_array($hospitalId, [3, 4], true));

        $provider = new class implements EncounterFactSourceProviderInterface {
            #[\Override]
            public static function factSources(): array
            {
                return [new EncounterFactSource(
                    pluginKey: 'stay',
                    key: 'stay.stay',
                    table: 'stay_facts',
                    label: new TranslatableMessage('Stay record'),
                    dimensions: [new FactDimension('stay.class', 'class', new TranslatableMessage('Length of stay'), [
                        new FactBucket('short', new TranslatableMessage('short')),
                    ])],
                    pluginRecord: true,
                )];
            }
        };

        return $this->explorerPluginDimensions(new EncounterFactSourceRegistry([$provider]), $access, $hospitalAccess);
    }

    private function filter(StatisticsFilterScope $scope, ?int $hospitalId = null): StatisticsFilter
    {
        return new StatisticsFilter($scope, $hospitalId, null, StatisticsFilterPeriod::Last12Months);
    }

    /**
     * @param list<AnalysisDimension> $dimensions
     *
     * @return list<string>
     */
    private function keys(array $dimensions): array
    {
        return array_map(static fn (AnalysisDimension $dimension): string => $dimension->key, $dimensions);
    }
}
