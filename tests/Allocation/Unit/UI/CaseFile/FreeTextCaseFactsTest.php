<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\UI\CaseFile;

use App\Allocation\Application\Security\VehicleReviewAttribute;
use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\AllocationReferringTerm;
use App\Allocation\Domain\Entity\AllocationVehicle;
use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\ReferringTerm;
use App\Allocation\Domain\Entity\Vehicle;
use App\Allocation\Domain\Enum\ReferringResolution;
use App\Allocation\Domain\Enum\VehicleType;
use App\Allocation\Domain\Enum\VehicleTypeBasis;
use App\Allocation\UI\CaseFile\FreeTextCaseFacts;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Invented call signs only. One allocation names a confirmed RTW, an open spelling, a rejected one and an alias of
 * a confirmed NEF; two of its referring terms resolve to the same hospital and one to none.
 */
final class FreeTextCaseFactsTest extends TestCase
{
    private \DateTimeImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-12-16 12:00');
    }

    public function testAnAllocationWithoutFactsHasEmptyFacts(): void
    {
        self::assertSame(
            ['vehicles' => [], 'pathogens' => [], 'unknown_pathogen' => false, 'referring_hospitals' => []],
            $this->facts(false)->forAllocation(new Allocation()),
        );
    }

    public function testTheSectionListsVehiclesPathogensAndReferringHospitals(): void
    {
        $area = new DispatchArea();
        $area->setName('Leitstelle Nord');

        $rtw = $this->vehicle(1, '3-83-1', VehicleType::RTW);
        $rtw->confirm(VehicleType::RTW, $area, $this->now);
        $open = $this->vehicle(2, '3-83-5', VehicleType::RTW);
        $rejected = $this->vehicle(3, '3-83-6', VehicleType::RTW);
        $rejected->reject($this->now);
        $nef = $this->vehicle(4, '3-82-1', VehicleType::NEF);
        $nef->confirm(VehicleType::NEF, null, $this->now);
        $alias = $this->vehicle(5, '3-82-9', VehicleType::UNKNOWN);
        $alias->linkAsAliasOf($nef, $this->now);

        $allocation = new Allocation();
        foreach ([$rtw, $open, $rejected, $alias] as $position => $vehicle) {
            $allocation->addVehicle(new AllocationVehicle($allocation, $vehicle, $position + 1, null));
        }
        $allocation->setFreeTextPathogens(['mrsa', 'no_such_code', 'noro'], true);

        $hospital = $this->hospital(7, 'Klinikum Musterstadt');
        $allocation->addReferringTerm(new AllocationReferringTerm($allocation, new ReferringTerm('muster', $this->now), $hospital, ReferringResolution::CATALOG_NAME));
        $allocation->addReferringTerm(new AllocationReferringTerm($allocation, new ReferringTerm('kms', $this->now), $hospital, ReferringResolution::CATALOG_NAME));
        $allocation->addReferringTerm(new AllocationReferringTerm($allocation, new ReferringTerm('irgendwo', $this->now), null, null));

        self::assertSame([
            'vehicles' => [
                ['call_sign' => 'MTK 3-83-1', 'type' => 'rtw', 'dispatch_area' => 'Leitstelle Nord', 'status' => 'confirmed', 'review_id' => null],
                ['call_sign' => 'MTK 3-83-5', 'type' => 'rtw', 'dispatch_area' => null, 'status' => 'proposed', 'review_id' => 2],
                ['call_sign' => 'MTK 3-82-1', 'type' => 'nef', 'dispatch_area' => null, 'status' => 'confirmed', 'review_id' => null],
            ],
            'pathogens' => ['mrsa', 'noro'],
            'unknown_pathogen' => true,
            'referring_hospitals' => ['Klinikum Musterstadt'],
        ], $this->facts(true)->forAllocation($allocation));
    }

    public function testOpenSpellingsLinkToTheReviewOnlyForThoseWhoMayDecide(): void
    {
        $allocation = new Allocation();
        $allocation->addVehicle(new AllocationVehicle($allocation, $this->vehicle(2, '3-83-5', VehicleType::RTW), 1, null));

        self::assertNull($this->facts(false)->forAllocation($allocation)['vehicles'][0]['review_id']);
    }

    private function facts(bool $mayDecideOpen): FreeTextCaseFacts
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturnCallback(
            static fn (string $attribute, mixed $subject = null): bool => $mayDecideOpen
                && VehicleReviewAttribute::DECIDE === $attribute
                && $subject instanceof Vehicle
                && 'proposed' === $subject->getStatus()->value,
        );

        return new FreeTextCaseFacts($checker);
    }

    private function vehicle(int $id, string $callSign, VehicleType $type): Vehicle
    {
        $vehicle = new Vehicle($callSign, $type, VehicleTypeBasis::MIDDLE_GROUP, $this->now, 'MTK');
        new \ReflectionProperty(Vehicle::class, 'id')->setValue($vehicle, $id);

        return $vehicle;
    }

    private function hospital(int $id, string $name): Hospital
    {
        $hospital = new Hospital();
        $hospital->setName($name);
        new \ReflectionProperty(Hospital::class, 'id')->setValue($hospital, $id);

        return $hospital;
    }
}
