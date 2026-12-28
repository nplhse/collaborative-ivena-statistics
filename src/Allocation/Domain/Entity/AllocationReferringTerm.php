<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Entity;

use App\Allocation\Domain\Enum\ReferringResolution;
use Doctrine\ORM\Mapping as ORM;

/**
 * A referring hospital term named in the free text of an allocation, with the hospital it resolved to and the strategy
 * that resolved it (ADR 054, section 7). Without a resolved hospital both stay empty. Deleted with the allocation.
 */
#[ORM\Entity]
#[ORM\Table(name: 'allocation_referring_term')]
#[ORM\UniqueConstraint(name: 'uniq_allocation_referring_term', columns: ['allocation_id', 'referring_term_id'])]
#[ORM\Index(name: 'idx_allocation_referring_term_term', columns: ['referring_term_id'])]
#[ORM\Index(name: 'idx_allocation_referring_term_hospital', columns: ['resolved_hospital_id'])]
class AllocationReferringTerm
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Allocation::class, inversedBy: 'referringTerms')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Allocation $allocation;

    #[ORM\ManyToOne(targetEntity: ReferringTerm::class)]
    #[ORM\JoinColumn(nullable: false)]
    private ReferringTerm $referringTerm;

    #[ORM\ManyToOne(targetEntity: Hospital::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Hospital $resolvedHospital;

    #[ORM\Column(length: 32, nullable: true, enumType: ReferringResolution::class)]
    private ?ReferringResolution $resolvedBy;

    public function __construct(
        Allocation $allocation,
        ReferringTerm $referringTerm,
        ?Hospital $resolvedHospital,
        ?ReferringResolution $resolvedBy,
    ) {
        $this->allocation = $allocation;
        $this->referringTerm = $referringTerm;
        $this->resolvedHospital = $resolvedHospital;
        $this->resolvedBy = $resolvedHospital instanceof Hospital ? $resolvedBy : null;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAllocation(): Allocation
    {
        return $this->allocation;
    }

    public function getReferringTerm(): ReferringTerm
    {
        return $this->referringTerm;
    }

    public function getResolvedHospital(): ?Hospital
    {
        return $this->resolvedHospital;
    }

    public function getResolvedBy(): ?ReferringResolution
    {
        return $this->resolvedBy;
    }
}
