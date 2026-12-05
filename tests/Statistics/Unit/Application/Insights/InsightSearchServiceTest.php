<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\Insights;

use App\Statistics\Application\Insights\InsightDimensionKey;
use App\Statistics\Application\Insights\InsightDimensionProviderInterface;
use App\Statistics\Application\Insights\InsightDimensionRegistry;
use App\Statistics\Application\Insights\InsightNavPlacement;
use App\Statistics\Application\Insights\InsightSearchService;
use App\Statistics\UI\Http\Navigation\StatisticsNavigationUrlBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class InsightSearchServiceTest extends TestCase
{
    /**
     * The provider would return a hit for any term: below two characters after trimming nothing is searched.
     */
    public function testReturnsEmptyBelowMinimumLength(): void
    {
        $service = new InsightSearchService(
            new InsightDimensionRegistry([$this->provider(InsightDimensionKey::Indications, [
                ['id' => 1, 'label' => 'STEMI (1001)', 'code' => 1001, 'publicId' => null, 'contextLabel' => null],
            ])]),
            new StatisticsNavigationUrlBuilder($this->createStub(UrlGeneratorInterface::class)),
        );

        self::assertSame([], $service->search('S', new Request()));
        self::assertSame([], $service->search('  S  ', new Request()));
        self::assertCount(1, $service->search('ST', new Request()));
    }

    public function testAggregatesProviderHitsAcrossDimensions(): void
    {
        $indications = $this->provider(InsightDimensionKey::Indications, [
            ['id' => 1, 'label' => 'STEMI (1001)', 'code' => 1001, 'publicId' => null, 'contextLabel' => null],
        ]);
        $assignments = $this->provider(InsightDimensionKey::Assignments, [
            ['id' => 2, 'label' => 'Primary', 'code' => null, 'publicId' => null, 'contextLabel' => 'Assignment'],
        ]);

        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(
            static fn (string $route, array $params = []): string => sprintf(
                '/statistics/insights/%s/%d',
                $params['dimension'],
                $params['id'],
            ),
        );

        $service = new InsightSearchService(
            new InsightDimensionRegistry([$indications, $assignments]),
            new StatisticsNavigationUrlBuilder($urlGenerator),
        );

        $hits = $service->search('st', new Request());

        self::assertCount(2, $hits);
        self::assertSame(InsightDimensionKey::Indications, $hits[0]->dimension);
        self::assertSame('/statistics/insights/indications/1', $hits[0]->url);
        self::assertSame('Primary', $hits[1]->label);
        self::assertSame('Assignment', $hits[1]->contextLabel);
    }

    public function testInterleavesHitsSoLaterDimensionsAreNotStarved(): void
    {
        $indicationHits = [];
        for ($i = 1; $i <= 5; ++$i) {
            $indicationHits[] = [
                'id' => $i,
                'label' => 'Indication '.$i,
                'code' => null,
                'publicId' => null,
                'contextLabel' => null,
            ];
        }

        $indications = $this->provider(InsightDimensionKey::Indications, $indicationHits, 10);
        $departments = $this->provider(InsightDimensionKey::Departments, [
            ['id' => 101, 'label' => 'Innere Medizin', 'code' => null, 'publicId' => null, 'contextLabel' => null],
            ['id' => 102, 'label' => 'Chirurgie', 'code' => null, 'publicId' => null, 'contextLabel' => null],
        ], 40);
        $occasions = $this->provider(InsightDimensionKey::Occasions, [
            ['id' => 201, 'label' => 'Notfall', 'code' => null, 'publicId' => null, 'contextLabel' => null],
        ], 50);

        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('/statistics/insights/x/1');

        $service = new InsightSearchService(
            new InsightDimensionRegistry([$indications, $departments, $occasions]),
            new StatisticsNavigationUrlBuilder($urlGenerator),
        );

        $hits = $service->search('in', new Request());
        $dimensions = array_map(
            static fn (\App\Statistics\Application\Insights\InsightSearchHit $hit): InsightDimensionKey => $hit->dimension,
            $hits,
        );

        self::assertCount(5, $hits);
        self::assertSame(InsightDimensionKey::Indications, $hits[0]->dimension);
        self::assertSame(InsightDimensionKey::Departments, $hits[1]->dimension);
        self::assertSame(InsightDimensionKey::Occasions, $hits[2]->dimension);
        self::assertContains(InsightDimensionKey::Departments, $dimensions);
        self::assertContains(InsightDimensionKey::Occasions, $dimensions);
        self::assertSame('Innere Medizin', $hits[1]->label);
        self::assertSame('Notfall', $hits[2]->label);
    }

    public function testCapsDefaultSearchAtFiveInterleavedHits(): void
    {
        $indicationHits = [];
        for ($i = 1; $i <= 5; ++$i) {
            $indicationHits[] = [
                'id' => $i,
                'label' => 'Indication '.$i,
                'code' => null,
                'publicId' => null,
                'contextLabel' => null,
            ];
        }
        $departmentHits = [];
        for ($i = 1; $i <= 5; ++$i) {
            $departmentHits[] = [
                'id' => 100 + $i,
                'label' => 'Department '.$i,
                'code' => null,
                'publicId' => null,
                'contextLabel' => null,
            ];
        }
        $occasionHits = [];
        for ($i = 1; $i <= 5; ++$i) {
            $occasionHits[] = [
                'id' => 200 + $i,
                'label' => 'Occasion '.$i,
                'code' => null,
                'publicId' => null,
                'contextLabel' => null,
            ];
        }

        $service = new InsightSearchService(
            new InsightDimensionRegistry([
                $this->provider(InsightDimensionKey::Indications, $indicationHits, 10),
                $this->provider(InsightDimensionKey::Departments, $departmentHits, 40),
                $this->provider(InsightDimensionKey::Occasions, $occasionHits, 50),
            ]),
            new StatisticsNavigationUrlBuilder($this->createStub(UrlGeneratorInterface::class)),
        );

        $hits = $service->search('in', new Request());

        self::assertCount(InsightSearchService::MAX_RESULTS, $hits);
        self::assertSame(InsightDimensionKey::Indications, $hits[0]->dimension);
        self::assertSame(InsightDimensionKey::Departments, $hits[1]->dimension);
        self::assertSame(InsightDimensionKey::Occasions, $hits[2]->dimension);
        self::assertSame(InsightDimensionKey::Departments, $hits[4]->dimension);
    }

    public function testCapsCompareSearchAtFiveInterleavedHits(): void
    {
        $indicationHits = [];
        for ($i = 1; $i <= 5; ++$i) {
            $indicationHits[] = [
                'id' => $i,
                'label' => 'Indication '.$i,
                'code' => null,
                'publicId' => null,
                'contextLabel' => null,
            ];
        }

        $indications = $this->provider(InsightDimensionKey::Indications, $indicationHits, 10);
        $departments = $this->provider(InsightDimensionKey::Departments, [
            ['id' => 101, 'label' => 'Innere Medizin', 'code' => null, 'publicId' => null, 'contextLabel' => null],
            ['id' => 102, 'label' => 'Chirurgie', 'code' => null, 'publicId' => null, 'contextLabel' => null],
        ], 40);
        $occasions = $this->provider(InsightDimensionKey::Occasions, [
            ['id' => 201, 'label' => 'Notfall', 'code' => null, 'publicId' => null, 'contextLabel' => null],
        ], 50);
        $assignments = $this->provider(InsightDimensionKey::Assignments, [
            ['id' => 301, 'label' => 'Primär', 'code' => null, 'publicId' => null, 'contextLabel' => null],
        ], 30);

        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('/statistics/insights/x/1');

        $service = new InsightSearchService(
            new InsightDimensionRegistry([$indications, $departments, $occasions, $assignments]),
            new StatisticsNavigationUrlBuilder($urlGenerator),
        );

        $hits = $service->search('in', new Request(), maxResults: InsightSearchService::COMPARE_MAX_RESULTS);

        self::assertCount(5, $hits);
        self::assertSame(InsightDimensionKey::Indications, $hits[0]->dimension);
        self::assertSame(InsightDimensionKey::Assignments, $hits[1]->dimension);
        self::assertSame(InsightDimensionKey::Departments, $hits[2]->dimension);
        self::assertSame(InsightDimensionKey::Occasions, $hits[3]->dimension);
        self::assertSame(InsightDimensionKey::Indications, $hits[4]->dimension);
    }

    public function testCanRestrictSearchToOneDimension(): void
    {
        $indications = $this->provider(InsightDimensionKey::Indications, [
            ['id' => 1, 'label' => 'STEMI (1001)', 'code' => 1001, 'publicId' => null, 'contextLabel' => null],
        ]);
        $assignments = $this->provider(InsightDimensionKey::Assignments, [
            ['id' => 2, 'label' => 'Primary', 'code' => null, 'publicId' => null, 'contextLabel' => 'Assignment'],
        ]);

        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('/statistics/insights/assignments/2');

        $service = new InsightSearchService(
            new InsightDimensionRegistry([$indications, $assignments]),
            new StatisticsNavigationUrlBuilder($urlGenerator),
        );

        $hits = $service->search('st', new Request(), InsightDimensionKey::Assignments);

        self::assertCount(1, $hits);
        self::assertSame(InsightDimensionKey::Assignments, $hits[0]->dimension);
        self::assertSame(2, $hits[0]->id);
    }

    /**
     * @param list<array{id: int, label: string, code: ?int, publicId: ?string, contextLabel: ?string}> $hits
     */
    private function provider(InsightDimensionKey $key, array $hits, ?int $navOrder = null): InsightDimensionProviderInterface
    {
        $provider = $this->createStub(InsightDimensionProviderInterface::class);
        $provider->method('key')->willReturn($key);
        $provider->method('navOrder')->willReturn($navOrder ?? (InsightDimensionKey::Indications === $key ? 10 : 30));
        $provider->method('navPlacement')->willReturn(InsightNavPlacement::Primary);
        $provider->method('featuredOnOverview')->willReturn(InsightDimensionKey::Indications === $key);
        $provider->method('searchEntities')->willReturn($hits);

        return $provider;
    }
}
