<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Encounter\Contract\Display\EncounterListCell;
use App\Encounter\Contract\Display\EncounterListColumn;
use App\Encounter\Contract\Display\EncounterListColumnProviderInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final readonly class InpatientStayEncounterListColumn implements EncounterListColumnProviderInterface
{
    public const string KEY = 'inpatient_stay_test_encounter';

    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    #[\Override]
    public function columns(): array
    {
        if (!$this->authorizationChecker->isGranted(InpatientStayUiAccess::ROLE)) {
            return [];
        }

        return [new EncounterListColumn(self::KEY, 'inpatient_stay_test.list_column', 'inpatient_stay_test')];
    }

    #[\Override]
    public function cellsForEncounters(array $encounterIds, array $columns): array
    {
        $cells = [];
        foreach ($encounterIds as $encounterId) {
            $cells[self::KEY][$encounterId] = new EncounterListCell('@InpatientStayTest/list_cell.html.twig', ['encounterId' => $encounterId]);
        }

        return $cells;
    }
}
