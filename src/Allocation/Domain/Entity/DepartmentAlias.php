<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Entity;

use App\Shared\Infrastructure\Audit\Attribute as Audit;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[Audit\Audited]
#[ORM\Entity]
#[ORM\Table(name: 'department_alias')]
#[ORM\UniqueConstraint(name: 'uniq_department_alias_normalized_name', columns: ['normalized_name'])]
#[ORM\Index(name: 'idx_department_alias_department', columns: ['department_id'])]
final class DepartmentAlias extends ReferenceNameAlias
{
    #[Assert\NotNull]
    #[ORM\ManyToOne(targetEntity: Department::class, inversedBy: 'aliases')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Department $department;

    public function __construct(
        ?Department $department,
        string $name,
        string $classification,
        string $source,
        ?string $note = null,
        ?string $validFrom = null,
        ?string $validTo = null,
    ) {
        parent::__construct($name, $classification, $source, $note, $validFrom, $validTo);
        $this->department = $department;
        $department?->addAlias($this);
    }

    #[\Override]
    public function getOwner(): ?Department
    {
        return $this->department;
    }

    public function getDepartment(): ?Department
    {
        return $this->department;
    }

    public function setDepartment(?Department $department): void
    {
        $this->department = $department;
    }
}
