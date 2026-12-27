<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\Infection;

use App\Admin\UI\Http\Controller\AbstractReferenceNameAliasCrud;
use App\Allocation\Domain\Entity\InfectionAlias;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * @extends AbstractReferenceNameAliasCrud<InfectionAlias>
 */
#[IsGranted('ROLE_ADMIN')]
final class InfectionAliasCrudController extends AbstractReferenceNameAliasCrud
{
    #[\Override]
    public static function getEntityFqcn(): string
    {
        return InfectionAlias::class;
    }

    #[\Override]
    protected function ownerProperty(): string
    {
        return 'infection';
    }

    #[\Override]
    protected function createAlias(string $name, string $classification): InfectionAlias
    {
        return new InfectionAlias(null, $name, $classification, self::SOURCE);
    }
}
