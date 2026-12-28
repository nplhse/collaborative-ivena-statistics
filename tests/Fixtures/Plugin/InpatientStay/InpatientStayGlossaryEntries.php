<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Allocation\Application\Explore\Catalog\CatalogGlossaryEntry;
use App\Allocation\Application\Explore\Catalog\CatalogGlossaryEntryProviderInterface;
use App\Tests\Fixtures\Plugin\InpatientStay\Controller\ListInpatientStaysController;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final readonly class InpatientStayGlossaryEntries implements CatalogGlossaryEntryProviderInterface
{
    public const string KEY = 'inpatient_stay_test';

    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    #[\Override]
    public function glossaryEntries(): array
    {
        if (!$this->authorizationChecker->isGranted(InpatientStayUiAccess::ROLE)) {
            return [];
        }

        return [new CatalogGlossaryEntry(
            key: self::KEY,
            titleKey: 'inpatient_stay_test.glossary.title',
            introKey: 'inpatient_stay_test.glossary.intro',
            translationDomain: 'inpatient_stay_test',
            icon: 'tabler:book',
            route: ListInpatientStaysController::ROUTE,
        )];
    }
}
