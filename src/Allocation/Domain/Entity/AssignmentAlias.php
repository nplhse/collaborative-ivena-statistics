<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Entity;

use App\Shared\Infrastructure\Audit\Attribute as Audit;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[Audit\Audited]
#[ORM\Entity]
#[ORM\Table(name: 'assignment_alias')]
#[ORM\UniqueConstraint(name: 'uniq_assignment_alias_normalized_name', columns: ['normalized_name'])]
#[ORM\Index(name: 'idx_assignment_alias_assignment', columns: ['assignment_id'])]
final class AssignmentAlias extends ReferenceNameAlias
{
    #[Assert\NotNull]
    #[ORM\ManyToOne(targetEntity: Assignment::class, inversedBy: 'aliases')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Assignment $assignment;

    public function __construct(
        ?Assignment $assignment,
        string $name,
        string $classification,
        string $source,
        ?string $note = null,
        ?string $validFrom = null,
        ?string $validTo = null,
    ) {
        parent::__construct($name, $classification, $source, $note, $validFrom, $validTo);
        $this->assignment = $assignment;
        $assignment?->addAlias($this);
    }

    #[\Override]
    public function getOwner(): ?Assignment
    {
        return $this->assignment;
    }

    public function getAssignment(): ?Assignment
    {
        return $this->assignment;
    }

    public function setAssignment(?Assignment $assignment): void
    {
        $this->assignment = $assignment;
    }
}
