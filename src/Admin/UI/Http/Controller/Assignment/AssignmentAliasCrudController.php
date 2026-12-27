<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\Assignment;

use App\Admin\UI\Http\Controller\AbstractReferenceNameAliasCrud;
use App\Allocation\Domain\Entity\AssignmentAlias;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * @extends AbstractReferenceNameAliasCrud<AssignmentAlias>
 */
#[IsGranted('ROLE_ADMIN')]
final class AssignmentAliasCrudController extends AbstractReferenceNameAliasCrud
{
    #[\Override]
    public static function getEntityFqcn(): string
    {
        return AssignmentAlias::class;
    }

    #[\Override]
    protected function ownerProperty(): string
    {
        return 'assignment';
    }

    #[\Override]
    protected function createAlias(string $name, string $classification): AssignmentAlias
    {
        return new AssignmentAlias(null, $name, $classification, self::SOURCE);
    }
}
