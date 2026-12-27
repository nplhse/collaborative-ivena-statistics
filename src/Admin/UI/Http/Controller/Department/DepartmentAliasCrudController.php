<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\Department;

use App\Admin\UI\Http\Controller\AbstractReferenceNameAliasCrud;
use App\Allocation\Domain\Entity\DepartmentAlias;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * @extends AbstractReferenceNameAliasCrud<DepartmentAlias>
 */
#[IsGranted('ROLE_ADMIN')]
final class DepartmentAliasCrudController extends AbstractReferenceNameAliasCrud
{
    #[\Override]
    public static function getEntityFqcn(): string
    {
        return DepartmentAlias::class;
    }

    #[\Override]
    protected function ownerProperty(): string
    {
        return 'department';
    }

    #[\Override]
    protected function createAlias(string $name, string $classification): DepartmentAlias
    {
        return new DepartmentAlias(null, $name, $classification, self::SOURCE);
    }
}
