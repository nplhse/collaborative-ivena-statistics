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

    /**
     * The import creates rows with SQL (`VehicleRegistryInterface`); the constructor mirrors it: a spelling without a
     * code takes the dispatch area of its allocation as assumed.
     */
    public function __construct(
        string $callSign,
        VehicleType $type,
        VehicleTypeBasis $typeBasis,
        \DateTimeImmutable $createdAt,
        ?string $regionCode = null,
        ?DispatchArea $assumedDispatchArea = null,
    ) {
        $this->callSign = $callSign;
        $this->regionCode = $regionCode;
        if (null === $regionCode && $assumedDispatchArea instanceof DispatchArea) {
            $this->dispatchArea = $assumedDispatchArea;
            $this->dispatchAreaBasis = VehicleDispatchAreaBasis::ASSUMED;
        }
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

    /**
     * Confirms the spelling in the review (ADR 054). A type that differs from the proposal counts as chosen by hand.
     * A spelling with a regional code takes the chosen dispatch area, or none when it is unknown. Without a code the area
     * is part of the unique key and stays as assumed from the allocation, so it is confirmed as it is.
     */
    public function confirm(VehicleType $type, ?DispatchArea $dispatchArea, \DateTimeImmutable $now): void
    {
        if (null !== $this->regionCode) {
            $this->dispatchArea = $dispatchArea;
        } elseif (!$this->dispatchArea instanceof DispatchArea) {
            throw new \DomainException('A vehicle without regional code needs the dispatch area of its allocations.');
        }

        if ($type !== $this->type) {
            $this->type = $type;
            $this->typeBasis = VehicleTypeBasis::MANUAL;
        }

        $this->dispatchAreaBasis = $this->dispatchArea instanceof DispatchArea ? VehicleDispatchAreaBasis::ASSIGNED : null;
        $this->status = VehicleStatus::CONFIRMED;
        $this->updatedAt = $now;
    }

    public function reject(\DateTimeImmutable $now): void
    {
        $this->status = VehicleStatus::REJECTED;
        $this->updatedAt = $now;
    }

    /**
     * Sets the dispatch area of an open spelling with a regional code, as the bulk action of the review does for all
     * open spellings of one code. The spelling stays open and is confirmed on its own.
     */
    public function assignDispatchArea(DispatchArea $dispatchArea, \DateTimeImmutable $now): void
    {
        if (null === $this->regionCode || VehicleStatus::PROPOSED !== $this->status) {
            throw new \DomainException('Only an open spelling with a regional code takes a dispatch area.');
        }

        $this->dispatchArea = $dispatchArea;
        $this->dispatchAreaBasis = VehicleDispatchAreaBasis::ASSIGNED;
        $this->updatedAt = $now;
    }

    /**
     * Sends a decided spelling back to the open list (administrators, ADR 054). Type and dispatch area stay as they are.
     */
    public function reopen(\DateTimeImmutable $now): void
    {
        if ($this->aliasOf instanceof self) {
            throw new \DomainException('An alias is reopened by unlinking it.');
        }

        $this->status = VehicleStatus::PROPOSED;
        $this->updatedAt = $now;
    }

    /**
     * Links the spelling as an alias of a canonical spelling (ADR 054). Aliases are one level deep: the canonical row is
     * no alias, and the caller re-points the aliases of this row first.
     */
    public function linkAsAliasOf(self $canonical, \DateTimeImmutable $now): void
    {
        if ($canonical === $this || $canonical->aliasOf instanceof self) {
            throw new \DomainException('A spelling can only be an alias of another canonical spelling.');
        }

        $this->aliasOf = $canonical;
        $this->updatedAt = $now;
    }

    /**
     * Unlinks an alias; the spelling is open again and appears in the worklist.
     */
    public function unlinkAlias(\DateTimeImmutable $now): void
    {
        if (!$this->aliasOf instanceof self) {
            throw new \DomainException('Only an alias can be unlinked.');
        }

        $this->aliasOf = null;
        $this->status = VehicleStatus::PROPOSED;
        $this->updatedAt = $now;
    }
}
