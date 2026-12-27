<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Entity;

use App\Shared\Infrastructure\Audit\Attribute as Audit;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[Audit\Audited]
#[ORM\Entity]
#[ORM\Table(name: 'speciality_alias')]
#[ORM\UniqueConstraint(name: 'uniq_speciality_alias_normalized_name', columns: ['normalized_name'])]
#[ORM\Index(name: 'idx_speciality_alias_speciality', columns: ['speciality_id'])]
final class SpecialityAlias extends ReferenceNameAlias
{
    #[Assert\NotNull]
    #[ORM\ManyToOne(targetEntity: Speciality::class, inversedBy: 'aliases')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Speciality $speciality;

    public function __construct(
        ?Speciality $speciality,
        string $name,
        string $classification,
        string $source,
        ?string $note = null,
        ?string $validFrom = null,
        ?string $validTo = null,
    ) {
        parent::__construct($name, $classification, $source, $note, $validFrom, $validTo);
        $this->speciality = $speciality;
        $speciality?->addAlias($this);
    }

    #[\Override]
    public function getOwner(): ?Speciality
    {
        return $this->speciality;
    }

    public function getSpeciality(): ?Speciality
    {
        return $this->speciality;
    }

    public function setSpeciality(?Speciality $speciality): void
    {
        $this->speciality = $speciality;
    }
}
