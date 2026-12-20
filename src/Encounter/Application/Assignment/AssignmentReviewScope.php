<?php

declare(strict_types=1);

namespace App\Encounter\Application\Assignment;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Application\Dimension\EncounterDimensionRegistry;
use App\Encounter\Application\Plugin\EncounterPluginResolver;
use App\Encounter\Application\Security\EncounterAttribute;
use App\Encounter\Application\Security\EncounterGrantSubject;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * The assignment conflicts a viewer may review at a hospital (ADR 028 amendment, ADR 059, #2900): those of schemas
 * whose plugin the viewer holds REVIEW for. With REVIEW for all plugins (or as administrator) every schema counts,
 * also the schemas of removed plugins.
 */
final readonly class AssignmentReviewScope
{
    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
        private EncounterDimensionRegistry $schemas,
        private EncounterPluginResolver $plugins,
    ) {
    }

    /**
     * @return list<string>|null the schemas, or null for every schema
     */
    public function schemasFor(Hospital $hospital): ?array
    {
        if ($this->authorizationChecker->isGranted(EncounterAttribute::REVIEW, new EncounterGrantSubject($hospital, null))) {
            return null;
        }

        return array_values(array_filter(
            $this->schemas->schemas(),
            fn (string $schema): bool => $this->authorizationChecker->isGranted(
                EncounterAttribute::REVIEW,
                new EncounterGrantSubject($hospital, $this->plugins->ofSchema($schema)),
            ),
        ));
    }
}
