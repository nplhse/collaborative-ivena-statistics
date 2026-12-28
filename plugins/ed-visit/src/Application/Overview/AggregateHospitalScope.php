<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Application\Overview;

use App\Encounter\Application\Contract\EncounterAccessGrantRepositoryInterface;
use App\Encounter\Application\Security\EncounterAttribute;
use App\Encounter\Application\Security\EncounterGrantSubject;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use Cois\Plugin\EdVisit\Application\Contract\EncounterOverviewReaderInterface;
use Cois\Plugin\EdVisit\EdVisitBundle;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Hospitals whose encounter data the current user may see as descriptive aggregates (#1055):
 * administrators every hospital with stored visits, everyone else the hospitals of their encounter
 * grants with VIEW_AGGREGATES. Read by the encounter analytics page in Statistics, one hospital at a time.
 */
final readonly class AggregateHospitalScope
{
    public function __construct(
        private Security $security,
        private EncounterAccessGrantRepositoryInterface $grantRepository,
        private EncounterOverviewReaderInterface $overviewReader,
    ) {
    }

    /**
     * @return array<int, string> hospital id => name, ordered by name
     */
    public function forCurrentUser(): array
    {
        if ($this->security->isGranted(UserRole::ADMIN)) {
            return $this->overviewReader->hospitalsWithVisits();
        }

        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return [];
        }

        $hospitals = [];
        foreach ($this->grantRepository->findForUser($user) as $grant) {
            $hospital = $grant->getHospital();
            $hospitalId = $hospital->getId();
            if (null !== $hospitalId && $this->security->isGranted(EncounterAttribute::VIEW_AGGREGATES, new EncounterGrantSubject($hospital, EdVisitBundle::pluginKey()))) {
                $hospitals[$hospitalId] = (string) $hospital->getName();
            }
        }

        asort($hospitals);

        return $hospitals;
    }
}
