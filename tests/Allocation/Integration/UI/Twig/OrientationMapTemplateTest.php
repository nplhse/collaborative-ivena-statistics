<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\UI\Twig;

use App\Allocation\Application\DTO\CatalogOrientationMap;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * The branches of the orientation map partial (legend and hints). Which map an allocation gets is tested in
 * CatalogOrientationMapFactoryTest (#1348).
 */
final class OrientationMapTemplateTest extends KernelTestCase
{
    private const string BAND = '{"type":"FeatureCollection","features":[{"type":"Feature","properties":{"value":600},"geometry":null}]}';

    public function testADisabledMapRendersNothing(): void
    {
        self::assertSame('', trim($this->render(CatalogOrientationMap::disabled())));
    }

    /**
     * @param list<string> $legend swatch suffixes in order; empty when there is no legend
     */
    #[DataProvider('mapProvider')]
    public function testTheLegendFollowsWhatTheMapShows(CatalogOrientationMap $map, array $legend, string $hint): void
    {
        $crawler = new Crawler($this->render($map));

        self::assertSame(
            'The map could not be loaded. Reload the page to try again.',
            $crawler->filter('[data-testid="catalog-orientation-map"]')->attr('data-catalog-orientation-map-error-text-value'),
        );
        self::assertSame($legend, $crawler->filter('.catalog-orientation-map-legend-swatch')->each(
            static fn (Crawler $swatch): string => str_replace('catalog-orientation-map-legend-swatch catalog-orientation-map-legend-swatch-', '', (string) $swatch->attr('class')),
        ));
        self::assertStringContainsString($hint, $crawler->filter('.catalog-orientation-map-hint')->text());
    }

    /**
     * @return array<string, array{map: CatalogOrientationMap, legend: list<string>, hint: string}>
     */
    public static function mapProvider(): array
    {
        return [
            'the origin area only' => [
                'map' => new CatalogOrientationMap(enabled: true, highlightKey: 'frankfurt'),
                'legend' => [],
                'hint' => 'The map is for orientation only',
            ],
            'a route to the hospital' => [
                'map' => new CatalogOrientationMap(enabled: true, highlightKey: 'frankfurt', markerLatitude: 50.11, markerLongitude: 8.68, showRoute: true),
                'legend' => ['origin', 'destination'],
                'hint' => 'The origin is the dispatch area, not a precise incident location.',
            ],
            'other hospitals of a secondary transport' => [
                'map' => new CatalogOrientationMap(enabled: true, highlightKey: 'frankfurt', markerLatitude: 50.11, markerLongitude: 8.68, showRoute: true, contextMarkers: [['label' => 'Sendeklinik', 'lat' => 50.12, 'lng' => 8.69]]),
                'legend' => ['origin', 'destination', 'context'],
                'hint' => 'The sending hospital is not recorded in the data.',
            ],
            'an isochrone band for the recorded duration' => [
                'map' => new CatalogOrientationMap(enabled: true, highlightKey: 'frankfurt', markerLatitude: 50.11, markerLongitude: 8.68, showRoute: true, isochronesGeoJson: self::band(), recordedTravelMinutes: 8),
                'legend' => ['origin', 'destination', 'isochrone-outside', 'isochrone-band'],
                'hint' => 'Highlighted is the part of the car isochrone',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function band(): array
    {
        /* @var array<string, mixed> */
        return json_decode(self::BAND, true, 512, \JSON_THROW_ON_ERROR);
    }

    private function render(CatalogOrientationMap $map): string
    {
        return self::getContainer()->get(Environment::class)->render('@Allocation/catalog/_orientation_map.html.twig', [
            'orientationMap' => $map,
            'orientationMapEmbed' => true,
        ]);
    }
}
