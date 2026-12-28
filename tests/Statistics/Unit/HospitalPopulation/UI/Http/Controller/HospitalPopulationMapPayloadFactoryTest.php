<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\HospitalPopulation\UI\Http\Controller;

use App\Statistics\HospitalPopulation\Application\DTO\HospitalPopulationKpis;
use App\Statistics\HospitalPopulation\Application\DTO\HospitalPopulationMapChoroplethFeature;
use App\Statistics\HospitalPopulation\Application\DTO\HospitalPopulationMapMarker;
use App\Statistics\HospitalPopulation\Application\DTO\HospitalPopulationParticipationResult;
use App\Statistics\HospitalPopulation\UI\Http\Controller\HospitalPopulationMapPayloadFactory;
use PHPUnit\Framework\TestCase;

final class HospitalPopulationMapPayloadFactoryTest extends TestCase
{
    public function testMapsMarkersAndChoroplethFeatures(): void
    {
        $result = new HospitalPopulationParticipationResult(
            // The map payload does not read the KPIs or the regional coverage.
            new \ReflectionClass(HospitalPopulationKpis::class)->newInstanceWithoutConstructor(),
            [],
            [
                new HospitalPopulationMapMarker(1, 'Clinic A', 50.11, 8.68, 400, 'full', 'urban', true),
                new HospitalPopulationMapMarker(2, 'Clinic B', 49.87, 8.65, 120, 'unknown', 'rural', false),
            ],
            [new HospitalPopulationMapChoroplethFeature(9, 'Darmstadt', 'DE-HE-411', 2, 1, 50.0)],
        );

        self::assertSame([
            'markers' => [
                ['id' => 1, 'name' => 'Clinic A', 'lat' => 50.11, 'lng' => 8.68, 'beds' => 400, 'careLevel' => 'full', 'location' => 'urban', 'isParticipating' => true],
                ['id' => 2, 'name' => 'Clinic B', 'lat' => 49.87, 'lng' => 8.65, 'beds' => 120, 'careLevel' => 'unknown', 'location' => 'rural', 'isParticipating' => false],
            ],
            // The dispatch area id is not part of the payload.
            'choropleth' => [
                ['geoFeatureKey' => 'DE-HE-411', 'landkreis' => 'Darmstadt', 'population' => 2, 'participants' => 1, 'coverage' => 50.0],
            ],
        ], new HospitalPopulationMapPayloadFactory()->create($result));
    }
}
