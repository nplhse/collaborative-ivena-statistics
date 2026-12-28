<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Entity;

use App\Shared\Infrastructure\Audit\Attribute as Audit;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[Audit\Audited]
#[ORM\Entity]
#[ORM\Table(name: 'infection_alias')]
#[ORM\UniqueConstraint(name: 'uniq_infection_alias_normalized_name', columns: ['normalized_name'])]
#[ORM\Index(name: 'idx_infection_alias_infection', columns: ['infection_id'])]
final class InfectionAlias extends ReferenceNameAlias
{
    #[Assert\NotNull]
    #[ORM\ManyToOne(targetEntity: Infection::class, inversedBy: 'aliases')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Infection $infection;

    public function __construct(
        ?Infection $infection,
        string $name,
        string $classification,
        string $source,
        ?string $note = null,
        ?string $validFrom = null,
        ?string $validTo = null,
    ) {
        parent::__construct($name, $classification, $source, $note, $validFrom, $validTo);
        $this->infection = $infection;
        $infection?->addAlias($this);
    }

    #[\Override]
    public function getOwner(): ?Infection
    {
        return $this->infection;
    }

    public function getInfection(): ?Infection
    {
        return $this->infection;
    }

    public function setInfection(?Infection $infection): void
    {
        $this->infection = $infection;
    }
}
