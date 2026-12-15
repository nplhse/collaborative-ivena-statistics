<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Entity;

use App\Allocation\Domain\Enum\VehicleDispatchAreaBasis;
use App\Allocation\Domain\Enum\VehicleStatus;
use App\Allocation\Domain\Enum\VehicleType;
use App\Allocation\Domain\Enum\VehicleTypeBasis;
use App\Shared\Infrastructure\Audit\Attribute as Audit;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One spelling of an EMS vehicle call sign found in the IVENA free text (ADR 054). A spelling with a regional code is
 * unique by code and call sign; one without a code by the assumed dispatch area and call sign. Rows are created by
 * `VehicleRegistryInterface` with an insert that ignores conflicts; confirmation and aliases follow in the review.
 */
#[Audit\Audited]
#[ORM\Entity]
#[ORM\Table(name: 'vehicle')]
#[ORM\UniqueConstraint(name: 'uniq_vehicle_region_code_call_sign', columns: ['region_code', 'call_sign'], options: ['where' => '(region_code IS NOT NULL)'])]
#[ORM\UniqueConstraint(name: 'uniq_vehicle_dispatch_area_call_sign', columns: ['dispatch_area_id', 'call_sign'], options: ['where' => '(region_code IS NULL)'])]
#[ORM\Index(name: 'idx_vehicle_dispatch_area', columns: ['dispatch_area_id'])]
#[ORM\Index(name: 'idx_vehicle_alias_of', columns: ['alias_of_id'])]
class Vehicle
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 8, nullable: true)]
    private ?string $regionCode = null;

    #[ORM\Column(length: 16)]
    private string $callSign;

    #[ORM\ManyToOne(targetEntity: DispatchArea::class)]
    #[ORM\JoinColumn(nullable: true)]
    private ?DispatchArea $dispatchArea = null;

    #[ORM\Column(length: 16, nullable: true, enumType: VehicleDispatchAreaBasis::class)]
    private ?VehicleDispatchAreaBasis $dispatchAreaBasis = null;

    #[ORM\Column(length: 16, enumType: VehicleType::class)]
    private VehicleType $type;

    #[ORM\Column(length: 16, enumType: VehicleTypeBasis::class)]
    private VehicleTypeBasis $typeBasis;

    #[ORM\Column(length: 16, enumType: VehicleStatus::class)]
    private VehicleStatus $status = VehicleStatus::PROPOSED;

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Vehicle $aliasOf = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    public function __construct(string $callSign, VehicleType $type, VehicleTypeBasis $typeBasis, \DateTimeImmutable $createdAt)
    {
        $this->callSign = $callSign;
        $this->type = $type;
        $this->typeBasis = $typeBasis;
        $this->createdAt = $createdAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRegionCode(): ?string
    {
        return $this->regionCode;
    }

    public function getCallSign(): string
    {
        return $this->callSign;
    }

    public function getDispatchArea(): ?DispatchArea
    {
        return $this->dispatchArea;
    }

    public function getDispatchAreaBasis(): ?VehicleDispatchAreaBasis
    {
        return $this->dispatchAreaBasis;
    }

    public function getType(): VehicleType
    {
        return $this->type;
    }

    public function getTypeBasis(): VehicleTypeBasis
    {
        return $this->typeBasis;
    }

    public function getStatus(): VehicleStatus
    {
        return $this->status;
    }

    public function getAliasOf(): ?self
    {
        return $this->aliasOf;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
