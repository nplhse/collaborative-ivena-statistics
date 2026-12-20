<?php

declare(strict_types=1);

namespace App\Encounter\Application\Display;

use App\Allocation\Application\Contracts\HospitalLookupInterface;
use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Application\Plugin\EncounterPluginResolver;
use App\Encounter\Application\Security\EncounterAttribute;
use App\Encounter\Application\Security\EncounterGrantSubject;
use App\Encounter\Contract\Display\RecordSection;
use App\Encounter\Contract\Display\RecordSectionProviderInterface;
use App\Encounter\Contract\Display\RecordSectionReaderInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Record sections of every encounter schema for one encounter (extension point `encounter.record_section`,
 * ADR 037). A provider's sections are shown only with VIEW_CASES on the encounter's hospital for the provider's plugin
 * (ADR 059, #2900); callers check VIEW_CASES on the hospital for any plugin first (base data of the encounter).
 */
final readonly class RecordSectionRegistry implements RecordSectionReaderInterface
{
    /**
     * @param iterable<RecordSectionProviderInterface> $providers
     */
    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
        private EncounterPluginResolver $plugins,
        private HospitalLookupInterface $hospitals,
        #[AutowireIterator(RecordSectionProviderInterface::TAG)]
        private iterable $providers,
    ) {
    }

    /**
     * @return list<RecordSection>
     */
    public function forEncounter(int $encounterId, Hospital $hospital): array
    {
        $sections = [];
        foreach ($this->providers as $provider) {
            if (!$this->isGranted(EncounterAttribute::VIEW_CASES, $hospital, $provider)) {
                continue;
            }

            foreach ($provider->sectionsForEncounter($encounterId) as $section) {
                $sections[] = $section;
            }
        }

        return $sections;
    }

    #[\Override]
    public function visibleSections(int $encounterId, int $hospitalId): array
    {
        $hospital = $this->hospitals->findById($hospitalId);

        return $hospital instanceof Hospital ? $this->forEncounter($encounterId, $hospital) : [];
    }

    /**
     * Whether the user holds REVIEW for a plugin with records at the encounter. An encounter does not store which
     * schema proposed its assignment; without a deciding schema the assignment comes from these records. An encounter
     * without records of any plugin belongs to no plugin: only REVIEW for all plugins counts.
     */
    public function mayReviewAssignment(int $encounterId, Hospital $hospital): bool
    {
        $withRecords = false;
        foreach ($this->providers as $provider) {
            if ([] === $provider->sectionsForEncounter($encounterId)) {
                continue;
            }

            if ($this->isGranted(EncounterAttribute::REVIEW, $hospital, $provider)) {
                return true;
            }

            $withRecords = true;
        }

        return !$withRecords
            && $this->authorizationChecker->isGranted(EncounterAttribute::REVIEW, new EncounterGrantSubject($hospital, null));
    }

    private function isGranted(string $attribute, Hospital $hospital, RecordSectionProviderInterface $provider): bool
    {
        return $this->authorizationChecker->isGranted($attribute, new EncounterGrantSubject($hospital, $this->plugins->ofObject($provider)));
    }
}
