<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Entity;

use App\Shared\Infrastructure\Audit\Attribute as Audit;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[Audit\Audited]
#[ORM\Entity]
#[ORM\Table(name: 'occasion_alias')]
#[ORM\UniqueConstraint(name: 'uniq_occasion_alias_normalized_name', columns: ['normalized_name'])]
#[ORM\Index(name: 'idx_occasion_alias_occasion', columns: ['occasion_id'])]
final class OccasionAlias extends ReferenceNameAlias
{
    #[Assert\NotNull]
    #[ORM\ManyToOne(targetEntity: Occasion::class, inversedBy: 'aliases')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Occasion $occasion;

    public function __construct(
        ?Occasion $occasion,
        string $name,
        string $classification,
        string $source,
        ?string $note = null,
        ?string $validFrom = null,
        ?string $validTo = null,
    ) {
        parent::__construct($name, $classification, $source, $note, $validFrom, $validTo);
        $this->occasion = $occasion;
        $occasion?->addAlias($this);
    }

    #[\Override]
    public function getOwner(): ?Occasion
    {
        return $this->occasion;
    }

    public function getOccasion(): ?Occasion
    {
        return $this->occasion;
    }

    public function setOccasion(?Occasion $occasion): void
    {
        $this->occasion = $occasion;
    }
}
