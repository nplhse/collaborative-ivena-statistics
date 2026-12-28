<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Application\Widget;

use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\Widget\OfferedWidget;
use App\Statistics\Application\Widget\OfferedWidgets;
use App\Statistics\Application\Widget\StatisticsWidgetRegistry;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayWidgets;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The widgets a scope offers (ADR 059, "Visibility and permissions"). An administrator may see every hospital, so only
 * the scope decides here; the permissions are covered by OverviewWidgetsControllerTest.
 */
#[ResetDatabase]
final class OfferedWidgetsTest extends KernelTestCase
{
    use EncounterTestFixtures;

    public function testTheOwnHospitalsOfferBothPoliciesForExactlyTheseHospitals(): void
    {
        $admin = $this->admin();
        $ids = [(int) $this->hospital(null)->getId(), (int) $this->hospital(null)->getId()];

        $offered = $this->offered($admin, StatisticsFilterScope::MyHospitals);

        self::assertSame([InpatientStayWidgets::MEAN_LENGTH_OF_STAY, InpatientStayWidgets::AGE], $this->keys($offered));
        foreach ($offered as $widget) {
            self::assertEqualsCanonicalizing($ids, $widget->query->hospitalIds);
        }
    }

    public function testThePublicScopeOffersOnlySharedWidgetsWithoutAHospitalList(): void
    {
        $offered = $this->offered($this->admin(), StatisticsFilterScope::Public);

        self::assertSame([InpatientStayWidgets::AGE], $this->keys($offered));
        self::assertNull($offered[0]->query->hospitalIds);
    }

    /**
     * The scope resolver returns no list for a state without hospitals. A widget would read this as all hospitals.
     */
    public function testAStateWithoutHospitalsOffersNothing(): void
    {
        self::assertSame([], $this->offered($this->admin(), StatisticsFilterScope::State, stateId: 999_999));
    }

    /**
     * @return list<OfferedWidget>
     */
    private function offered(User $user, StatisticsFilterScope $scope, ?int $stateId = null): array
    {
        $container = self::getContainer();
        $filter = new StatisticsFilter($scope, null, null, StatisticsFilterPeriod::AllTime, null, null, null, null, false, $stateId);

        $provider = $container->get(StatisticsWidgetRegistry::class)->forPlugin(InpatientStayWidgets::pluginKey());
        self::assertInstanceOf(InpatientStayWidgets::class, $provider);

        return $container->get(OfferedWidgets::class)->of($provider, new StatisticsContext($user, $filter));
    }

    /**
     * @param list<OfferedWidget> $offered
     *
     * @return list<string>
     */
    private function keys(array $offered): array
    {
        return array_map(static fn (OfferedWidget $widget): string => $widget->widget->key, $offered);
    }
}
