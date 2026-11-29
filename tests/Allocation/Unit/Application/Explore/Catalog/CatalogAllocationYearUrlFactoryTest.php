<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\Explore\Catalog;

use App\Allocation\Application\Explore\Catalog\CatalogAllocationYearUrlFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class CatalogAllocationYearUrlFactoryTest extends TestCase
{
    public function testBuildsAllocationListUrlForCalendarYear(): void
    {
        $factory = new CatalogAllocationYearUrlFactory($this->urlGenerator());

        $url = $factory->forYear(['occasion' => 12], 2024);

        self::assertSame('/app_explore_allocation_list?occasion=12&createdFrom=2024-01-01&createdUntil=2024-12-31', $url);
    }

    public function testMapsYearsWithCountsAndSkipsEmptyYears(): void
    {
        $factory = new CatalogAllocationYearUrlFactory($this->urlGenerator());

        $urls = $factory->forYears(
            ['indication' => 101],
            [
                ['year' => 2022, 'count' => 0],
                ['year' => 2023, 'count' => 4],
                ['year' => 2024, 'count' => 12],
            ],
        );

        self::assertSame([
            2023 => '/app_explore_allocation_list?indication=101&createdFrom=2023-01-01&createdUntil=2023-12-31',
            2024 => '/app_explore_allocation_list?indication=101&createdFrom=2024-01-01&createdUntil=2024-12-31',
        ], $urls);
    }

    public function testHospitalYearUsesHospitalFilter(): void
    {
        $factory = new CatalogAllocationYearUrlFactory($this->urlGenerator());

        $urls = $factory->forYears(['hospitalFilter' => '42'], [['year' => 2025, 'count' => 8]]);

        self::assertSame(
            [2025 => '/app_explore_allocation_list?hospitalFilter=42&createdFrom=2025-01-01&createdUntil=2025-12-31'],
            $urls,
        );
    }

    /**
     * Builds "/<route>?<params>" so every URL proves both the route and its parameters.
     */
    private function urlGenerator(): UrlGeneratorInterface
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(
            static fn (string $route, array $params = []): string => '/'.$route.'?'.http_build_query($params),
        );

        return $urlGenerator;
    }
}
