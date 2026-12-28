<?php

declare(strict_types=1);

namespace App\Allocation\Application\ReferenceCatalog\Validation;

use App\Allocation\Application\Contracts\ReferenceCatalogEntitiesInterface;
use App\Allocation\Application\ReferenceCatalog\ReferenceCatalogAliasConflictException;
use App\Allocation\Application\ReferenceCatalog\ReferenceNameAliasSpec;
use App\Allocation\Application\ReferenceCatalog\ReferenceNameCatalogGuard;
use App\Allocation\Application\ReferenceCatalog\ReferenceNameEntry;
use App\Allocation\Domain\Entity\Assignment;
use App\Allocation\Domain\Entity\AssignmentAlias;
use App\Allocation\Domain\Entity\Department;
use App\Allocation\Domain\Entity\DepartmentAlias;
use App\Allocation\Domain\Entity\Infection;
use App\Allocation\Domain\Entity\InfectionAlias;
use App\Allocation\Domain\Entity\Occasion;
use App\Allocation\Domain\Entity\OccasionAlias;
use App\Allocation\Domain\Entity\ReferenceNameAlias;
use App\Allocation\Domain\Entity\Speciality;
use App\Allocation\Domain\Entity\SpecialityAlias;
use App\Allocation\Domain\ReferenceNameKey;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

final class ReferenceNameAvailableValidator extends ConstraintValidator
{
    public function __construct(
        private readonly ReferenceCatalogEntitiesInterface $catalog,
    ) {
    }

    #[\Override]
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ReferenceNameAvailable) {
            throw new UnexpectedTypeException($constraint, ReferenceNameAvailable::class);
        }

        [$entryClass, $aliasClass] = match (true) {
            $value instanceof Department, $value instanceof DepartmentAlias => [Department::class, DepartmentAlias::class],
            $value instanceof Speciality, $value instanceof SpecialityAlias => [Speciality::class, SpecialityAlias::class],
            $value instanceof Assignment, $value instanceof AssignmentAlias => [Assignment::class, AssignmentAlias::class],
            $value instanceof Occasion, $value instanceof OccasionAlias => [Occasion::class, OccasionAlias::class],
            $value instanceof Infection, $value instanceof InfectionAlias => [Infection::class, InfectionAlias::class],
            default => throw new UnexpectedValueException($value, 'department, speciality, assignment, occasion, infection or an alias of one'),
        };

        $key = ReferenceNameKey::normalize((string) $value->getName());
        if ('' === $key) {
            return;
        }

        foreach ($this->catalog->findAll($aliasClass) as $alias) {
            if ($alias !== $value && $alias->getNormalizedName() === $key) {
                $this->violation($constraint->isAliasMessage, (string) $alias->getOwner()?->getName());

                return;
            }
        }

        if (!$value instanceof ReferenceNameAlias) {
            return;
        }

        foreach ($this->catalog->findAll($entryClass) as $entry) {
            if (ReferenceNameKey::normalize((string) $entry->getName()) === $key) {
                $this->violation($constraint->isNameMessage, (string) $entry->getName());

                return;
            }
        }

        $this->checkVariant($value, $constraint);
    }

    /** An alias must not turn an isolation bed into a normal one, or change the side of "mit/ohne Beatmung". */
    private function checkVariant(ReferenceNameAlias $alias, ReferenceNameAvailable $constraint): void
    {
        $owner = $alias->getOwner();
        if (null === $owner) {
            return;
        }

        $name = (string) $owner->getName();
        try {
            new ReferenceNameCatalogGuard()->assertNoConflicts([
                new ReferenceNameEntry($name, [], [new ReferenceNameAliasSpec($alias->getName(), $alias->getClassification(), $alias->getSource())]),
            ]);
        } catch (ReferenceCatalogAliasConflictException) {
            $this->violation($constraint->variantMessage, $name);
        }
    }

    private function violation(string $message, string $entry): void
    {
        $this->context->buildViolation($message)
            ->setParameter('{{ entry }}', $entry)
            ->atPath('name')
            ->addViolation();
    }
}
