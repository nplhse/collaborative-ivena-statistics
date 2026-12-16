<?php

declare(strict_types=1);

namespace App\Allocation\Application\DataCatalog;

use App\Allocation\Application\DTO\DataCatalog\ValueRange;
use App\Allocation\Application\Explore\DataCatalog\CodeLabels;
use App\Allocation\Application\Explore\DataCatalog\DataCatalogContributorInterface;
use App\Allocation\Application\Explore\DataCatalog\DataObjectDefinition;
use App\Allocation\Application\Explore\DataCatalog\GlossaryReference;
use App\Allocation\Application\Explore\DataCatalog\VariableDefinition;
use App\Allocation\Application\Explore\DataCatalog\VariableGroupDefinition;
use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\AllocationVehicle;
use App\Allocation\Domain\Entity\Assignment;
use App\Allocation\Domain\Entity\Department;
use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\IndicationGroup;
use App\Allocation\Domain\Entity\IndicationNormalized;
use App\Allocation\Domain\Entity\Infection;
use App\Allocation\Domain\Entity\MciCase;
use App\Allocation\Domain\Entity\Occasion;
use App\Allocation\Domain\Entity\SecondaryTransport;
use App\Allocation\Domain\Entity\Speciality;
use App\Allocation\Domain\Entity\State;
use App\Allocation\Domain\Entity\Vehicle;
use App\Allocation\Domain\Enum\Pathogen;

/**
 * Core data objects and reference objects of the Allocation context (#1415, #1492, #1499). Public
 * ids, the case id hash, free-text notes and editorial descriptions, display order, the import
 * reference, owners and the users who created or changed a record are left out on purpose; so are
 * mapping tables (aliases, raw indications) and the many-to-many link between indications and
 * indication groups.
 */
final readonly class AllocationDataCatalogContributor implements DataCatalogContributorInterface
{
    private const string DOMAIN = 'allocation';

    #[\Override]
    public function dataObjects(): array
    {
        return [
            $this->allocation(),
            $this->mciCase(),
            $this->hospital(),
            $this->dispatchArea(),
            $this->state(),
            $this->named('speciality', Speciality::class, 'tabler:hierarchy-2'),
            $this->named('department', Department::class, 'tabler:bed'),
            $this->indicationNormalized(),
            $this->indicationGroup(),
            $this->named('assignment', Assignment::class, 'tabler:transfer'),
            $this->named('infection', Infection::class, 'tabler:virus'),
            $this->named('occasion', Occasion::class, 'tabler:flag'),
            $this->named('secondary_transport', SecondaryTransport::class, 'tabler:helicopter'),
            $this->vehicle(),
            $this->allocationVehicle(),
        ];
    }

    private function allocation(): DataObjectDefinition
    {
        $enumLabels = CodeLabels::fromEnumLabel('messages');

        return new DataObjectDefinition('allocation', Allocation::class, self::DOMAIN, 'tabler:ambulance', [
            new VariableGroupDefinition('time', [
                new VariableDefinition('allocation.created_at', 'createdAt'),
                new VariableDefinition('allocation.arrival_at', 'arrivalAt'),
            ]),
            new VariableGroupDefinition('patient', [
                new VariableDefinition('allocation.age', 'age', new ValueRange(0, 99, 'data_catalog.unit.years')),
                new VariableDefinition('allocation.gender', 'gender', codeLabels: $enumLabels),
                new VariableDefinition('allocation.is_pregnant', 'isPregnant'),
            ]),
            new VariableGroupDefinition('urgency', [
                new VariableDefinition('allocation.urgency', 'urgency', codeLabels: $enumLabels, glossary: $this->glossary('urgency')),
            ]),
            new VariableGroupDefinition('clinical', [
                new VariableDefinition('allocation.indication_raw', 'indicationRaw'),
                new VariableDefinition('allocation.indication_normalized', 'indicationNormalized'),
                new VariableDefinition('allocation.secondary_indication_raw', 'secondaryIndicationRaw'),
                new VariableDefinition('allocation.secondary_indication_normalized', 'secondaryIndicationNormalized'),
                new VariableDefinition('allocation.is_cpr', 'isCPR'),
                new VariableDefinition('allocation.is_ventilated', 'isVentilated'),
                new VariableDefinition('allocation.is_shock', 'isShock'),
                new VariableDefinition('allocation.infection', 'infection'),
                new VariableDefinition('allocation.assessment_airway', 'assessment.airway', codeLabels: $enumLabels),
                new VariableDefinition('allocation.assessment_breathing', 'assessment.breathing', codeLabels: $enumLabels),
                new VariableDefinition('allocation.assessment_circulation', 'assessment.circulation', codeLabels: $enumLabels),
                new VariableDefinition('allocation.assessment_disability', 'assessment.disability', codeLabels: $enumLabels),
            ]),
            new VariableGroupDefinition('resources', [
                new VariableDefinition('allocation.requires_resus', 'requiresResus'),
                new VariableDefinition('allocation.requires_cathlab', 'requiresCathlab'),
            ]),
            new VariableGroupDefinition('transport', [
                new VariableDefinition('allocation.transport_type', 'transportType', codeLabels: $enumLabels, glossary: $this->glossary('transport-type')),
                new VariableDefinition('allocation.is_with_physician', 'isWithPhysician'),
                new VariableDefinition('allocation.secondary_transport', 'secondaryTransport'),
            ]),
            new VariableGroupDefinition('destination', [
                new VariableDefinition('allocation.hospital', 'hospital'),
                new VariableDefinition('allocation.speciality', 'speciality'),
                new VariableDefinition('allocation.department', 'department'),
                new VariableDefinition('allocation.department_was_closed', 'departmentWasClosed'),
            ]),
            new VariableGroupDefinition('context', [
                new VariableDefinition('allocation.assignment', 'assignment'),
                new VariableDefinition('allocation.occasion', 'occasion'),
                new VariableDefinition('allocation.is_work_accident', 'isWorkAccident'),
            ]),
            new VariableGroupDefinition('geography', [
                new VariableDefinition('allocation.dispatch_area', 'dispatchArea'),
                new VariableDefinition('allocation.state', 'state'),
            ]),
            // Facts of the free text (ADR 054); the vehicles are the object allocation_vehicle, the free text itself is not stored.
            new VariableGroupDefinition('free_text', [
                new VariableDefinition('allocation.free_text_extractor_version', 'freeTextExtractorVersion'),
                new VariableDefinition('allocation.free_text_pathogens', 'freeTextPathogens', codeLabels: CodeLabels::prefixed('pathogen.', self::DOMAIN), codeSetEnum: Pathogen::class),
                new VariableDefinition('allocation.free_text_unknown_pathogen', 'freeTextUnknownPathogen'),
            ]),
            $this->record('allocation', withTimestamps: false),
        ]);
    }

    /**
     * Vehicles named in the free text (ADR 054). The exact call sign is left out: it is blocked in research exports.
     */
    private function vehicle(): DataObjectDefinition
    {
        return new DataObjectDefinition('vehicle', Vehicle::class, self::DOMAIN, 'tabler:ambulance', [
            new VariableGroupDefinition('master_data', [
                new VariableDefinition('vehicle.region_code', 'regionCode'),
                new VariableDefinition('vehicle.type', 'type', codeLabels: CodeLabels::prefixed('vehicle.type.', self::DOMAIN)),
                new VariableDefinition('vehicle.type_basis', 'typeBasis'),
                new VariableDefinition('vehicle.status', 'status', codeLabels: CodeLabels::prefixed('vehicle.review.status.', self::DOMAIN)),
                new VariableDefinition('vehicle.alias_of', 'aliasOf'),
            ]),
            new VariableGroupDefinition('geography', [
                new VariableDefinition('vehicle.dispatch_area', 'dispatchArea'),
                new VariableDefinition('vehicle.dispatch_area_basis', 'dispatchAreaBasis'),
            ]),
            $this->record('vehicle'),
        ]);
    }

    private function allocationVehicle(): DataObjectDefinition
    {
        return new DataObjectDefinition('allocation_vehicle', AllocationVehicle::class, self::DOMAIN, 'tabler:link', [
            new VariableGroupDefinition('identification', [
                new VariableDefinition('allocation_vehicle.allocation', 'allocation'),
                new VariableDefinition('allocation_vehicle.vehicle', 'vehicle'),
                new VariableDefinition('allocation_vehicle.position', 'position'),
                new VariableDefinition('allocation_vehicle.written_prefix', 'writtenPrefix'),
            ]),
            $this->record('allocation_vehicle', withTimestamps: false),
        ]);
    }

    private function mciCase(): DataObjectDefinition
    {
        $enumLabels = CodeLabels::fromEnumLabel('messages');

        return new DataObjectDefinition('mci_case', MciCase::class, self::DOMAIN, 'tabler:users-group', [
            new VariableGroupDefinition('time', [
                new VariableDefinition('mci_case.created_at', 'createdAt'),
                new VariableDefinition('mci_case.arrival_at', 'arrivalAt'),
            ]),
            new VariableGroupDefinition('incident', [
                new VariableDefinition('mci_case.mci_id', 'mciId'),
                new VariableDefinition('mci_case.mci_title', 'mciTitle'),
            ]),
            new VariableGroupDefinition('patient', [
                new VariableDefinition('mci_case.age', 'age', new ValueRange(0, 99, 'data_catalog.unit.years')),
                new VariableDefinition('mci_case.gender', 'gender', codeLabels: $enumLabels),
                new VariableDefinition('mci_case.is_pregnant', 'isPregnant'),
            ]),
            new VariableGroupDefinition('urgency', [
                new VariableDefinition('mci_case.urgency', 'urgency', codeLabels: $enumLabels, glossary: $this->glossary('urgency')),
            ]),
            new VariableGroupDefinition('clinical', [
                new VariableDefinition('mci_case.indication_raw', 'indicationRaw'),
                new VariableDefinition('mci_case.indication_normalized', 'indicationNormalized'),
                new VariableDefinition('mci_case.is_cpr', 'isCPR'),
                new VariableDefinition('mci_case.is_ventilated', 'isVentilated'),
                new VariableDefinition('mci_case.is_shock', 'isShock'),
                new VariableDefinition('mci_case.infection', 'infection'),
            ]),
            new VariableGroupDefinition('resources', [
                new VariableDefinition('mci_case.requires_resus', 'requiresResus'),
                new VariableDefinition('mci_case.requires_cathlab', 'requiresCathlab'),
            ]),
            new VariableGroupDefinition('transport', [
                new VariableDefinition('mci_case.transport_type', 'transportType', codeLabels: $enumLabels, glossary: $this->glossary('transport-type')),
                new VariableDefinition('mci_case.is_with_physician', 'isWithPhysician'),
            ]),
            new VariableGroupDefinition('destination', [
                new VariableDefinition('mci_case.hospital', 'hospital'),
                new VariableDefinition('mci_case.speciality', 'speciality'),
                new VariableDefinition('mci_case.department', 'department'),
                new VariableDefinition('mci_case.department_was_closed', 'departmentWasClosed'),
            ]),
            new VariableGroupDefinition('context', [
                new VariableDefinition('mci_case.occasion', 'occasion'),
            ]),
            new VariableGroupDefinition('geography', [
                new VariableDefinition('mci_case.dispatch_area', 'dispatchArea'),
                new VariableDefinition('mci_case.state', 'state'),
            ]),
            $this->record('mci_case', withTimestamps: false),
        ]);
    }

    private function hospital(): DataObjectDefinition
    {
        return new DataObjectDefinition('hospital', Hospital::class, self::DOMAIN, 'tabler:building-hospital', [
            new VariableGroupDefinition('master_data', [
                new VariableDefinition('hospital.name', 'name'),
                new VariableDefinition('hospital.is_participating', 'isParticipating'),
                new VariableDefinition('hospital.participating_since', 'participatingSince'),
            ]),
            new VariableGroupDefinition('structure', [
                new VariableDefinition('hospital.size', 'size', codeLabels: CodeLabels::prefixed('hospital.size.', self::DOMAIN), glossary: $this->glossary('hospital-classifications', 'size')),
                new VariableDefinition('hospital.beds', 'beds'),
                new VariableDefinition('hospital.tier', 'tier', codeLabels: CodeLabels::prefixed('hospital.tier.', self::DOMAIN), glossary: $this->glossary('hospital-classifications', 'tier')),
                new VariableDefinition('hospital.location', 'location', codeLabels: CodeLabels::prefixed('hospital.location.', self::DOMAIN), glossary: $this->glossary('hospital-classifications', 'location')),
            ]),
            new VariableGroupDefinition('geography', [
                new VariableDefinition('hospital.postal_code', 'address.postalCode'),
                new VariableDefinition('hospital.city', 'address.city'),
                new VariableDefinition('hospital.latitude', 'latitude'),
                new VariableDefinition('hospital.longitude', 'longitude'),
                new VariableDefinition('hospital.dispatch_area', 'dispatchArea'),
                new VariableDefinition('hospital.state', 'state'),
            ]),
            $this->record('hospital'),
        ]);
    }

    private function dispatchArea(): DataObjectDefinition
    {
        return new DataObjectDefinition('dispatch_area', DispatchArea::class, self::DOMAIN, 'tabler:map-pin', [
            new VariableGroupDefinition('master_data', [
                new VariableDefinition('dispatch_area.name', 'name'),
            ]),
            new VariableGroupDefinition('geography', [
                new VariableDefinition('dispatch_area.state', 'state'),
            ]),
            $this->record('dispatch_area'),
        ]);
    }

    private function state(): DataObjectDefinition
    {
        return new DataObjectDefinition('state', State::class, self::DOMAIN, 'tabler:map', [
            new VariableGroupDefinition('master_data', [
                new VariableDefinition('state.name', 'name'),
            ]),
            $this->record('state'),
        ]);
    }

    private function indicationNormalized(): DataObjectDefinition
    {
        return new DataObjectDefinition('indication_normalized', IndicationNormalized::class, self::DOMAIN, 'tabler:heartbeat', [
            new VariableGroupDefinition('master_data', [
                new VariableDefinition('indication_normalized.code', 'code'),
                new VariableDefinition('indication_normalized.name', 'name'),
            ]),
            $this->record('indication_normalized'),
        ]);
    }

    private function indicationGroup(): DataObjectDefinition
    {
        return new DataObjectDefinition('indication_group', IndicationGroup::class, self::DOMAIN, 'tabler:stack-2', [
            new VariableGroupDefinition('master_data', [
                new VariableDefinition('indication_group.name', 'name'),
                new VariableDefinition('indication_group.category', 'category'),
            ]),
            $this->record('indication_group'),
        ]);
    }

    /**
     * A reference object whose only documented field is its name.
     *
     * @param class-string $entityClass
     */
    private function named(string $key, string $entityClass, string $icon): DataObjectDefinition
    {
        return new DataObjectDefinition($key, $entityClass, self::DOMAIN, $icon, [
            new VariableGroupDefinition('master_data', [
                new VariableDefinition($key.'.name', 'name'),
            ]),
            $this->record($key),
        ]);
    }

    /**
     * Surrogate id and, where the entity stores them, the record timestamps (#1499). Allocation and MCI
     * case store no record timestamp; their `created_at` is the IVENA time in the group `time`.
     */
    private function record(string $key, bool $withTimestamps = true): VariableGroupDefinition
    {
        $variables = [new VariableDefinition($key.'.id', 'id')];
        if ($withTimestamps) {
            $variables[] = new VariableDefinition($key.'.created_at', 'createdAt');
            $variables[] = new VariableDefinition($key.'.updated_at', 'updatedAt');
        }

        return new VariableGroupDefinition('record', $variables);
    }

    /**
     * A definition page of the Allocation glossary (`app_help_glossary_show`, #1507).
     */
    private function glossary(string $slug, ?string $section = null): GlossaryReference
    {
        return new GlossaryReference('app_help_glossary_show', ['slug' => $slug], $section);
    }
}
