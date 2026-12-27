<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\Occasion;

use App\Admin\UI\Http\Controller\AbstractReferenceNameAliasCrud;
use App\Allocation\Domain\Entity\OccasionAlias;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * @extends AbstractReferenceNameAliasCrud<OccasionAlias>
 */
#[IsGranted('ROLE_ADMIN')]
final class OccasionAliasCrudController extends AbstractReferenceNameAliasCrud
{
    #[\Override]
    public static function getEntityFqcn(): string
    {
        return OccasionAlias::class;
    }

    #[\Override]
    protected function ownerProperty(): string
    {
        return 'occasion';
    }

    #[\Override]
    protected function createAlias(string $name, string $classification): OccasionAlias
    {
        return new OccasionAlias(null, $name, $classification, self::SOURCE);
    }
}
