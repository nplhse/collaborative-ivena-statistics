<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Entity;

use App\Allocation\Domain\Enum\ReferringTermDecision;
use App\Shared\Infrastructure\Audit\Attribute as Audit;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The normalised words after a strong referral pattern in the IVENA free text, for example a town or a licence-plate
 * code (ADR 054, section 7). Which hospital a term means is decided on the term, so a decision applies to every linked
 * allocation. Rows are created by `ReferringTermRegistryInterface` with an insert that ignores conflicts; decisions
 * follow in the review.
 */
#[Audit\Audited]
#[ORM\Entity]
#[ORM\Table(name: 'referring_term')]
#[ORM\UniqueConstraint(name: 'uniq_referring_term_term', columns: ['term'])]
#[ORM\Index(name: 'idx_referring_term_hospital', columns: ['hospital_id'])]
class ReferringTerm
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 120)]
    private string $term;

    #[ORM\Column(length: 16, nullable: true, enumType: ReferringTermDecision::class)]
    private ?ReferringTermDecision $decision = null;

    #[ORM\ManyToOne(targetEntity: Hospital::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Hospital $hospital = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $place = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(string $term, \DateTimeImmutable $createdAt)
    {
        $this->term = $term;
        $this->createdAt = $createdAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTerm(): string
    {
        return $this->term;
    }

    public function getDecision(): ?ReferringTermDecision
    {
        return $this->decision;
    }

    public function getHospital(): ?Hospital
    {
        return $this->hospital;
    }

    public function getPlace(): ?string
    {
        return $this->place;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
