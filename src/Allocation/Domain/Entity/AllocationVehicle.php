<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Entity;

use App\Allocation\Domain\Enum\VehiclePrefix;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A vehicle named in the free text of an allocation (ADR 054): the spelling, its order in the text and the written
 * vehicle prefix. Deleted with the allocation.
 */
#[ORM\Entity]
#[ORM\Table(name: 'allocation_vehicle')]
#[ORM\UniqueConstraint(name: 'uniq_allocation_vehicle_position', columns: ['allocation_id', 'position'])]
#[ORM\Index(name: 'idx_allocation_vehicle_vehicle', columns: ['vehicle_id'])]
class AllocationVehicle
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Allocation::class, inversedBy: 'vehicles')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Allocation $allocation;

    #[ORM\ManyToOne(targetEntity: Vehicle::class)]
    #[ORM\JoinColumn(nullable: false)]
    private Vehicle $vehicle;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $position;

    #[ORM\Column(length: 16, nullable: true, enumType: VehiclePrefix::class)]
    private ?VehiclePrefix $writtenPrefix;

    public function __construct(Allocation $allocation, Vehicle $vehicle, int $position, ?VehiclePrefix $writtenPrefix)
    {
        $this->allocation = $allocation;
        $this->vehicle = $vehicle;
        $this->position = $position;
        $this->writtenPrefix = $writtenPrefix;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAllocation(): Allocation
    {
        return $this->allocation;
    }

    public function getVehicle(): Vehicle
    {
        return $this->vehicle;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getWrittenPrefix(): ?VehiclePrefix
    {
        return $this->writtenPrefix;
    }
}
