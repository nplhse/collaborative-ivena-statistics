<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Entity;

use App\Allocation\Domain\ReferenceNameKey;
use App\Allocation\Infrastructure\Repository\HospitalShortNameRepository;
use App\Shared\Infrastructure\Audit\Attribute as Audit;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A hospital short name as IVENA writes it into the column "Krankenhaus-Kurzname" of an export (#2646, ADR 055).
 * A hospital can have several names; each name, normalised like ReferenceNameKey, belongs to at most one hospital.
 * Without a hospital the name is unassigned: it was found in stored files but nobody assigned it yet.
 */
#[Audit\Audited]
#[ORM\Entity(repositoryClass: HospitalShortNameRepository::class)]
#[ORM\Table(name: 'hospital_short_name')]
#[ORM\UniqueConstraint(name: 'uniq_hospital_short_name_normalized', fields: ['normalizedName'])]
#[ORM\Index(name: 'idx_hospital_short_name_hospital', columns: ['hospital_id'])]
#[ORM\HasLifecycleCallbacks]
#[UniqueEntity(fields: ['normalizedName'], message: 'hospital_short_name.unique', errorPath: 'name')]
class HospitalShortName implements \Stringable
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** The spelling as first seen or entered, trimmed. */
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    #[ORM\Column(length: 255)]
    private string $name;

    #[ORM\Column(length: 255)]
    private string $normalizedName;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Hospital $hospital = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    public function __construct(string $name, ?Hospital $hospital = null)
    {
        $this->name = trim($name);
        $this->normalizedName = self::normalize($this->name);
        $this->hospital = $hospital;
        $this->createdAt = Clock::get()->now();
    }

    public static function normalize(string $name): string
    {
        return ReferenceNameKey::normalize($name);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** An empty name is refused by the validation (NotBlank), not here, so that a form can show the error. */
    public function setName(?string $name): void
    {
        $trimmed = trim((string) $name);
        $this->name = $trimmed;
        $this->normalizedName = self::normalize($trimmed);
    }

    public function getNormalizedName(): string
    {
        return $this->normalizedName;
    }

    public function getHospital(): ?Hospital
    {
        return $this->hospital;
    }

    public function setHospital(?Hospital $hospital): void
    {
        $this->hospital = $hospital;
    }

    public function isAssigned(): bool
    {
        return $this->hospital instanceof Hospital;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    #[ORM\PreUpdate]
    public function touch(): void
    {
        $this->updatedAt = Clock::get()->now();
    }

    #[\Override]
    public function __toString(): string
    {
        return $this->name;
    }
}
