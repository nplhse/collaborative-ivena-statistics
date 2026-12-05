<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Application\Insights;

use App\Allocation\Domain\Entity\IndicationGroup;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationGroupFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\Insights\InsightDimensionKey;
use App\Statistics\Application\Insights\InsightDimensionRegistry;
use App\Statistics\Application\Insights\InsightValueDirectoryService;
use App\Statistics\Application\Insights\InsightValueRow;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * The value list of an Insights dimension (#1041, #1857). June 2025, seven cases in three hospitals:
 * - hospital A: urgency 1 in Kardio twice, urgency 2 in Neuro once
 * - hospital B: urgency 2 in Kardio and in Neuro once each
 * - hospital C: urgency 2 in Neuro twice
 *
 * Augen and Zahn have no cases. With urgency = 1 two cases remain, both Kardio in hospital A.
 */
final class InsightValueDirectoryServiceTest extends DatabaseKernelTestCase
{
    use InsertsProjectionRowsTrait;

    public function testFrequencySortRanksByCountWithTiesInAlphabeticalOrder(): void
    {
        $this->arrangeSpecialityCases();

        $page = $this->listSpecialities('frequency');

        // Shares of the 7 cases: 4/7 = 57.1 %, 3/7 = 42.9 %.
        self::assertSame(7, $page['total']);
        self::assertSame([
            [1, 'Neuro', 4, '57.1%'],
            [2, 'Kardio', 3, '42.9%'],
            [3, 'Augen', 0, '0.0%'],
            [4, 'Zahn', 0, '0.0%'],
        ], $page['rows']);
    }

    public function testAlphabeticalSortIgnoresTheCounts(): void
    {
        $this->arrangeSpecialityCases();

        self::assertSame(['Augen', 'Kardio', 'Neuro', 'Zahn'], array_column($this->listSpecialities('alpha')['rows'], 1));
    }

    public function testTheDrawerFilterNarrowsTheCountsAndTheShareTotal(): void
    {
        $this->arrangeSpecialityCases();

        $page = $this->listSpecialities('frequency', new StatisticsDrawerFilter(urgency: 1));

        // Kardio holds both filtered cases: 2/2 = 100 %; the other values stay listed with 0.
        self::assertSame(2, $page['total']);
        self::assertSame([
            [1, 'Kardio', 2, '100.0%'],
            [2, 'Augen', 0, '0.0%'],
            [3, 'Neuro', 0, '0.0%'],
            [4, 'Zahn', 0, '0.0%'],
        ], $page['rows']);
    }

    /**
     * Without the filter the largest hospital holds 3 of 7 cases (43 %), so the list is shown. With urgency = 1 only
     * hospital A is left, and the list is withheld for a viewer without own hospitals.
     */
    public function testTheComparisonRuleIsCheckedOnTheFilteredCases(): void
    {
        $this->arrangeSpecialityCases();
        $viewer = UserFactory::createOne(['username' => 'insight-directory-viewer']);
        $service = self::getContainer()->get(InsightValueDirectoryService::class);
        $provider = self::getContainer()->get(InsightDimensionRegistry::class)->get(InsightDimensionKey::Specialities);

        self::assertFalse($service->isWithheld($provider, $this->context($viewer)));
        self::assertTrue($service->isWithheld($provider, $this->context($viewer, new StatisticsDrawerFilter(urgency: 1))));
    }

    /**
     * Indication groups count the cases of their member indications: the group holds Stroke (2 cases) and TIA
     * (1 case); STEMI (1 case) is in no group. The total counts every case with an indication.
     */
    public function testIndicationGroupsCountTheCasesOfTheirMembers(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['username' => 'insight-directory-groups']);
        $hospital = (int) HospitalFactory::createOne(['name' => 'Klinikum A', 'isParticipating' => true])->getId();
        $stroke = IndicationNormalizedFactory::createOne(['name' => 'Stroke', 'code' => 7201]);
        $tia = IndicationNormalizedFactory::createOne(['name' => 'TIA', 'code' => 7202]);
        $stemi = IndicationNormalizedFactory::createOne(['name' => 'STEMI', 'code' => 7203]);
        $neuro = IndicationGroupFactory::createOne(['name' => 'Neuro Group', 'createdBy' => $user, 'category' => 'Neuro']);
        IndicationGroupFactory::createOne(['name' => 'Empty Group', 'createdBy' => $user, 'category' => 'Other']);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $group = $entityManager->find(IndicationGroup::class, $neuro->getId());
        self::assertNotNull($group);
        $group->addIndication($stroke);
        $group->addIndication($tia);
        $entityManager->flush();

        foreach ([$stroke, $stroke, $tia, $stemi] as $day => $indication) {
            $this->insertProjectionRow(\sprintf('2025-06-%02d 10:00:00', $day + 2), ['hospital_id' => $hospital, 'indication_normalized_id' => $indication->getId()]);
        }

        $page = $this->list(InsightDimensionKey::IndicationGroups, 'frequency');

        self::assertSame(4, $page['total']);
        self::assertSame([[1, 'Neuro Group', 3, '75.0%'], [2, 'Empty Group', 0, '0.0%']], $page['rows']);
    }

    /**
     * @return array{total: int, rows: list<array{int|null, string, int, string}>}
     */
    private function listSpecialities(string $sort, ?StatisticsDrawerFilter $drawer = null): array
    {
        return $this->list(InsightDimensionKey::Specialities, $sort, $drawer);
    }

    /**
     * @return array{total: int, rows: list<array{int|null, string, int, string}>}
     */
    private function list(InsightDimensionKey $key, string $sort, ?StatisticsDrawerFilter $drawer = null): array
    {
        $provider = self::getContainer()->get(InsightDimensionRegistry::class)->get($key);
        $request = new Request();
        $request->setLocale('en');

        $page = self::getContainer()->get(InsightValueDirectoryService::class)
            ->list($provider, $this->context(null, $drawer), $request, null, $sort, 1, 25);

        return [
            'total' => $page->totalAllocations,
            'rows' => array_map(
                static fn (InsightValueRow $row): array => [$row->rank, $row->label, $row->count, $row->shareDisplay],
                $page->rows,
            ),
        ];
    }

    private function context(?User $viewer, ?StatisticsDrawerFilter $drawer = null): StatisticsContext
    {
        return new StatisticsContext(
            $viewer,
            new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::Month, 2025, 6),
            drawerFilter: $drawer,
        );
    }

    private function arrangeSpecialityCases(): void
    {
        self::bootKernel();

        // The catalog factories pick an existing user as the creator.
        UserFactory::createOne(['username' => 'insight-directory-catalog']);
        $kardio = (int) SpecialityFactory::createOne(['name' => 'Kardio'])->getId();
        $neuro = (int) SpecialityFactory::createOne(['name' => 'Neuro'])->getId();
        SpecialityFactory::createOne(['name' => 'Zahn']);
        SpecialityFactory::createOne(['name' => 'Augen']);
        // Own owners: the factory would otherwise share one owner, whose own hospitals never trigger the rule.
        $a = (int) HospitalFactory::createOne(['name' => 'Klinikum A', 'isParticipating' => true, 'owner' => UserFactory::createOne()])->getId();
        $b = (int) HospitalFactory::createOne(['name' => 'Klinikum B', 'isParticipating' => true, 'owner' => UserFactory::createOne()])->getId();
        $c = (int) HospitalFactory::createOne(['name' => 'Klinikum C', 'isParticipating' => true, 'owner' => UserFactory::createOne()])->getId();

        foreach ([[$a, 1, $kardio], [$a, 1, $kardio], [$a, 2, $neuro], [$b, 2, $kardio], [$b, 2, $neuro], [$c, 2, $neuro], [$c, 2, $neuro]] as $day => [$hospital, $urgency, $speciality]) {
            $this->insertProjectionRow(\sprintf('2025-06-%02d 10:00:00', $day + 2), [
                'hospital_id' => $hospital,
                'urgency_code' => $urgency,
                'speciality_id' => $speciality,
            ]);
        }
    }
}
