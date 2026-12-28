<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\Speciality;

use App\Admin\UI\Http\Controller\AbstractReferenceNameAliasCrud;
use App\Allocation\Domain\Entity\SpecialityAlias;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * @extends AbstractReferenceNameAliasCrud<SpecialityAlias>
 */
#[IsGranted('ROLE_ADMIN')]
final class SpecialityAliasCrudController extends AbstractReferenceNameAliasCrud
{
    #[\Override]
    public static function getEntityFqcn(): string
    {
        return SpecialityAlias::class;
    }

    #[\Override]
    protected function ownerProperty(): string
    {
        return 'speciality';
    }

    #[\Override]
    protected function createAlias(string $name, string $classification): SpecialityAlias
    {
        return new SpecialityAlias(null, $name, $classification, self::SOURCE);
    }
}
