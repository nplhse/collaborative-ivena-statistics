<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\Explore\Catalog;

use App\Allocation\Application\Explore\Catalog\CatalogActionFactory;
use App\Allocation\Application\Explore\Catalog\CatalogDimensionKey;
use App\Statistics\Application\TopList\TopListCatalogCrossReference;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class CatalogActionFactoryTest extends TestCase
{
    public function testSecondaryTransportActionLinksToAllocationListFilter(): void
    {
        $factory = $this->factory($this->urlGenerator());

        $actions = $factory->forSecondaryTransport(42);

        self::assertCount(3, $actions);
        self::assertTrue($actions[0]->primary);
        self::assertSame('/app_explore_allocation_list?secondaryTransport=42', $actions[0]->url);
        self::assertSame('/app_stats_insights_show?dimension=secondary-transports&id=42', $actions[1]->url);
        self::assertSame('/app_stats_top_lists_show?report=top_secondary_transports', $actions[2]->url);
    }

    public function testIndicationActionsIncludeInsightsAndTopList(): void
    {
        $factory = $this->factory($this->urlGenerator());

        $actions = $factory->forIndication(7, 101);

        self::assertCount(3, $actions);
        self::assertSame('/app_explore_allocation_list?indication=101', $actions[0]->url);
        self::assertSame('/app_stats_insights_show?dimension=indications&id=7', $actions[1]->url);
        self::assertSame('/app_stats_top_lists_show?report=top_diagnoses', $actions[2]->url);
        self::assertSame('tabler:list-numbers', $actions[2]->icon);
    }

    public function testIndicationActionsCanIncludeReviewWorklist(): void
    {
        $factory = $this->factory($this->urlGenerator());

        $actions = $factory->forIndication(7, 101, true);

        self::assertCount(4, $actions);
        self::assertSame('/app_tools_indication_review', $actions[2]->url);
        self::assertSame('/app_stats_top_lists_show?report=top_diagnoses', $actions[3]->url);
    }

    public function testDepartmentActionLinksToAllocationListFilterAndTopList(): void
    {
        $factory = $this->factory($this->urlGenerator());

        $actions = $factory->forDepartment(9);

        self::assertCount(3, $actions);
        self::assertSame('/app_explore_allocation_list?department=9', $actions[0]->url);
        self::assertSame('/app_stats_insights_show?dimension=departments&id=9', $actions[1]->url);
        self::assertSame('/app_stats_top_lists_show?report=top_departments', $actions[2]->url);
    }

    public function testIndicationGroupActionLinksToStatisticsDashboard(): void
    {
        $factory = $this->factory($this->urlGenerator());

        $actions = $factory->forIndicationGroup(3);

        self::assertCount(1, $actions);
        self::assertTrue($actions[0]->primary);
        self::assertSame('/app_stats_insights_show?dimension=indication-groups&id=3', $actions[0]->url);
    }

    public function testStateActionsIncludeAllocationsHospitalsAndDispatchAreas(): void
    {
        $factory = $this->factory($this->urlGenerator());

        $actions = $factory->forState(5);

        self::assertCount(3, $actions);
        self::assertSame('/app_explore_allocation_list?state=5', $actions[0]->url);
        self::assertSame('/app_explore_hospital_list?state=5', $actions[1]->url);
        self::assertSame('/app_explore_dispatch_area_list?state=5', $actions[2]->url);
    }

    public function testDispatchAreaActionLinksToAllocationListFilter(): void
    {
        $factory = $this->factory($this->urlGenerator());

        $actions = $factory->forDispatchArea(11);

        self::assertCount(1, $actions);
        self::assertSame('/app_explore_allocation_list?dispatchArea=11', $actions[0]->url);
    }

    public function testDispatchAreaAddsImportActionWhenExactlyOneHospitalIsAccessible(): void
    {
        $factory = $this->factory($this->urlGenerator());

        $actions = $factory->forDispatchArea(11, 77);

        self::assertCount(2, $actions);
        self::assertSame('/app_explore_allocation_list?dispatchArea=11', $actions[0]->url);
        self::assertSame('/app_import_index?hospitalId=77', $actions[1]->url);
        self::assertSame('tabler:file-import', $actions[1]->icon);
    }

    public function testHospitalActionsFollowPermissions(): void
    {
        $factory = $this->factory($this->urlGenerator());

        $actions = $factory->forHospital(9, 'da-public-id', true, true, true);

        self::assertCount(4, $actions);
        self::assertTrue($actions[0]->primary);
        self::assertSame('/app_explore_allocation_list?hospitalFilter=9', $actions[0]->url);
        self::assertSame('/app_import_index?hospitalId=9', $actions[1]->url);
        self::assertSame('/app_explore_dispatch_area_show?publicId=da-public-id', $actions[2]->url);
        self::assertSame('/app_stats_benchmarking?scope=hospital&hospital=9&period=last_12_months&comparison_scope=hospital_cohort&comparison_period=all', $actions[3]->url);
        self::assertSame('tabler:scale', $actions[3]->icon);
    }

    public function testHospitalActionsOmitRestrictedLinks(): void
    {
        $factory = $this->factory($this->urlGenerator());

        $actions = $factory->forHospital(9, 'da-public-id', false, false, false);

        self::assertCount(1, $actions);
        self::assertFalse($actions[0]->primary);
        self::assertSame('/app_explore_dispatch_area_show?publicId=da-public-id', $actions[0]->url);
    }

    public function testInfectionActionLinksToAllocationListFilterAndTopList(): void
    {
        $factory = $this->factory($this->urlGenerator());

        $actions = $factory->forInfection(8);

        self::assertCount(3, $actions);
        self::assertSame('/app_explore_allocation_list?infection=8', $actions[0]->url);
        self::assertSame('/app_stats_insights_show?dimension=infections&id=8', $actions[1]->url);
        self::assertSame('/app_stats_top_lists_show?report=top_infections', $actions[2]->url);
    }

    public function testCatalogListActionForMappedDimension(): void
    {
        $factory = $this->factory($this->urlGenerator());

        $action = $factory->forCatalogList(CatalogDimensionKey::Speciality);

        self::assertNotNull($action);
        self::assertSame('/app_stats_top_lists_show?report=top_specialities', $action->url);
    }

    public function testCatalogListActionIsNullWhenDimensionHasNoTopList(): void
    {
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->expects(self::never())->method('generate');
        $factory = $this->factory($urlGenerator);

        $action = $factory->forCatalogList(CatalogDimensionKey::Hospital);

        self::assertNull($action);
    }

    /**
     * Builds "/<route>?<params>" so every assertion proves both the route and its parameters.
     */
    private function urlGenerator(): UrlGeneratorInterface
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(
            static fn (string $route, array $params = []): string => '/'.$route.([] === $params ? '' : '?'.http_build_query($params)),
        );

        return $urlGenerator;
    }

    private function factory(UrlGeneratorInterface $urlGenerator): CatalogActionFactory
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturn('label');

        return new CatalogActionFactory($urlGenerator, $translator, new TopListCatalogCrossReference());
    }
}
