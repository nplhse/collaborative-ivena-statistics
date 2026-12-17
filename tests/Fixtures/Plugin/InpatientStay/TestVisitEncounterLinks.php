<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Encounter\Contract\Display\EncounterLinkProviderInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Links encounters with a `test_visit` record to the test bundle's explore page (#2714), so core tests cover the
 * hook for pages that list encounters, such as the assignment conflicts.
 *
 * @psalm-suppress UnusedClass Tagged via EncounterLinkProviderInterface.
 */
final readonly class TestVisitEncounterLinks implements EncounterLinkProviderInterface
{
    public function __construct(
        private Connection $connection,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    #[\Override]
    public function linksForEncounters(array $encounterIds): array
    {
        if ([] === $encounterIds) {
            return [];
        }

        $links = [];
        foreach ($this->connection->fetchFirstColumn('SELECT encounter_id FROM test_visit WHERE encounter_id IN (?)', [$encounterIds], [ArrayParameterType::INTEGER]) as $encounterId) {
            $links[(int) $encounterId] = $this->urlGenerator->generate('app_explore_inpatient_stays', ['encounterId' => (int) $encounterId]);
        }

        return $links;
    }
}
