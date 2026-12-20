<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Unit\Application\Matching;

use App\Encounter\Domain\Enum\Gender;
use Cois\Plugin\EdVisit\Application\Matching\MatchingAllocation;
use Cois\Plugin\EdVisit\Application\Matching\MatchingEncounter;
use Cois\Plugin\EdVisit\Domain\Enum\AnchorSource;
use Cois\Plugin\EdVisit\Domain\Enum\ArrivalMode;
use Cois\Plugin\EdVisit\Domain\Enum\ArrivalRoute;

/**
 * Hand-checkable matcher inputs on 12 October 2026. Defaults: female, 70 years, ambulance, no physician,
 * no work accident, so a visit at the arrival time scores time +4, gender +2, age +2, route +1 = 9 points.
 */
trait MatchingTestData
{
    private static function allocation(int $id, string $arrival = '10:00', string $gender = 'F', int $age = 70, bool $withPhysician = false, bool $workAccident = false, ?int $pzc = null): MatchingAllocation
    {
        return new MatchingAllocation($id, new \DateTimeImmutable('2026-10-12 '.$arrival), $gender, $age, $withPhysician, $workAccident, $pzc);
    }

    private static function visit(int $id, string $anchor = '10:05', Gender $gender = Gender::Female, int $age = 70, ?ArrivalMode $mode = ArrivalMode::Ambulance, ?bool $workAccident = null, AnchorSource $anchorSource = AnchorSource::Admission, ?string $diagram = null): MatchingEncounter
    {
        return new MatchingEncounter($id, new \DateTimeImmutable('2026-10-12 '.$anchor), $anchorSource, $gender, $age, $mode, ArrivalRoute::fromArrivalMode($mode), $workAccident, $diagram);
    }
}
