<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Review;

use App\Allocation\Application\Contracts\VehicleLookupInterface;
use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\Vehicle;
use App\Allocation\Domain\Enum\VehicleStatus;
use App\Allocation\Domain\Enum\VehicleType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Decisions of the vehicle review (ADR 054). Writes go through Doctrine, so the audit log records who changed a
 * spelling and when. The caller checks the permission (VehicleReviewVoter::DECIDE).
 */
final readonly class VehicleReviewService
{
    public function __construct(
        private EntityManagerInterface $em,
        private VehicleLookupInterface $vehicles,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Confirms the spelling. The dispatch area also goes to the given open spellings (the bulk option of the review, ids
     * from VehicleReviewReaderInterface::openWithoutDispatchAreaOfCode()); those stay open and are confirmed one by one.
     *
     * @param list<int> $alsoAssignTo
     *
     * @return int open spellings that took the dispatch area in addition
     */
    public function confirm(Vehicle $vehicle, VehicleType $type, ?DispatchArea $dispatchArea, array $alsoAssignTo = []): int
    {
        $now = $this->clock->now();
        $vehicle->confirm($type, $dispatchArea, $now);

        $applied = 0;
        $ids = array_values(array_diff($alsoAssignTo, [$vehicle->getId()]));
        if ($dispatchArea instanceof DispatchArea && [] !== $ids) {
            foreach ($this->vehicles->findByIds($ids) as $other) {
                if (VehicleStatus::PROPOSED === $other->getStatus() && $other->getRegionCode() === $vehicle->getRegionCode() && !$other->getDispatchArea() instanceof DispatchArea) {
                    $other->assignDispatchArea($dispatchArea, $now);
                    ++$applied;
                }
            }
        }

        $this->em->flush();

        return $applied;
    }

    public function reject(Vehicle $vehicle): void
    {
        $vehicle->reject($this->clock->now());
        $this->em->flush();
    }

    public function find(int $id): ?Vehicle
    {
        return $this->vehicles->findById($id);
    }

    /**
     * Sends a decided spelling back to the open list (administrators; VehicleReviewVoter::CORRECT).
     */
    public function reopen(Vehicle $vehicle): void
    {
        $vehicle->reopen($this->clock->now());
        $this->em->flush();
    }

    /**
     * Merges the spelling into a canonical one: it and its own aliases become aliases of the canonical spelling, whose
     * status, type and dispatch area then count for all of them (ADR 054). An alias as target stands for its canonical
     * spelling.
     */
    public function merge(Vehicle $vehicle, Vehicle $target): void
    {
        $canonical = $target->getAliasOf() ?? $target;
        $now = $this->clock->now();

        if ($canonical === $vehicle) {
            throw new \DomainException('A spelling cannot be merged into one of its own aliases.');
        }

        foreach ($this->vehicles->findAliasesOf($vehicle) as $alias) {
            $alias->unlinkAlias($now);
            $alias->linkAsAliasOf($canonical, $now);
        }
        $vehicle->linkAsAliasOf($canonical, $now);

        $this->em->flush();
    }

    /**
     * Unlinks an alias; it is open again.
     */
    public function unlink(Vehicle $alias): void
    {
        $alias->unlinkAlias($this->clock->now());
        $this->em->flush();
    }
}
