<?php

declare(strict_types=1);

namespace App\Allocation\UI\Http\DTO;

use App\Allocation\Application\Allocations\AllocationCreatedAtRange;
use App\Allocation\Application\Allocations\AllocationCreatedAtRangeParser;
use App\Allocation\Application\Allocations\AllocationListHospitalScopeResolver;
use App\Allocation\Application\Export\DTO\AllocationListFilterCriteria;
use App\Allocation\Application\Filter\OptionalRelationFilter;
use App\Allocation\Application\Filter\VehicleFilterRule;
use App\Allocation\Domain\Enum\ClosureAtAssignment;
use App\Allocation\UI\Twig\AllocationListColumns;
use App\Shared\Domain\Validation\Constraints\DatabaseIdRange;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class AllocationQueryParametersDTO
{
    public function __construct(
        #[Assert\GreaterThan(0)]
        public int $page = 1,

        #[Assert\Range(min: 1, max: 100)]
        public int $limit = 50,

        #[Assert\Length(max: 2048)]
        public ?string $cursor = null,

        #[Assert\Choice(choices: ['asc', 'desc'])]
        public string $orderBy = 'desc',

        #[Assert\Choice(choices: AllocationListColumns::SORT_KEYS)]
        public string $sortBy = 'arrivalAt',

        #[Assert\GreaterThan(0)]
        #[DatabaseIdRange]
        public ?int $importId = null,

        public ?string $tier = null,

        public ?string $location = null,

        public ?string $size = null,

        public ?string $urgency = null,

        #[DatabaseIdRange]
        public ?int $dispatchArea = null,

        #[DatabaseIdRange]
        public ?int $state = null,

        #[Assert\Choice(choices: [0, 1])]
        public ?int $requiresResus = null,

        #[Assert\Choice(choices: [0, 1])]
        public ?int $requiresCathlab = null,

        #[DatabaseIdRange]
        public ?int $indication = null,

        #[Assert\Regex(pattern: '/^(?:none|\d+)?$/')]
        #[DatabaseIdRange]
        public ?string $secondaryIndication = null,

        #[Assert\Regex(pattern: '/^(?:none|any|\d+)?$/')]
        #[DatabaseIdRange]
        public ?string $secondaryTransport = null,

        #[Assert\Choice(choices: [0, 1])]
        public ?int $isVentilated = null,

        #[Assert\Choice(choices: [0, 1])]
        public ?int $isShock = null,

        #[Assert\Choice(choices: [0, 1])]
        public ?int $isCPR = null,

        #[Assert\Choice(choices: [0, 1])]
        public ?int $isPregnant = null,

        #[Assert\Choice(choices: [0, 1])]
        public ?int $isWorkAccident = null,

        #[Assert\Regex(pattern: '/^(?:0|1)?$/')]
        public ?string $isInfectious = null,

        #[Assert\Regex(pattern: '/^(?:none|any|\d+)?$/')]
        #[DatabaseIdRange]
        public ?string $infection = null,

        #[DatabaseIdRange]
        public ?int $department = null,

        #[DatabaseIdRange]
        public ?int $speciality = null,

        #[DatabaseIdRange]
        public ?int $assignment = null,

        #[Assert\Regex(pattern: '/^(?:none|\d+)?$/')]
        #[DatabaseIdRange]
        public ?string $occasion = null,

        #[Assert\Choice(choices: [0, 1])]
        public ?int $departmentWasClosed = null,

        // The filter form submits '' for "all"; Choice only skips null, so '' must be listed.
        #[Assert\Choice(choices: ['', ClosureAtAssignment::CLOSED->value, ClosureAtAssignment::OPEN->value, ClosureAtAssignment::UNKNOWN->value])]
        public ?string $closureAtAssignment = null,

        public ?string $transportType = null,

        // `any` or a vehicle type (ADR 054); an unknown value is dropped silently by the filter rule.
        public ?string $vehicle = null,

        // Legacy parameter; an empty value means no scope, like a missing one.
        #[Assert\Choice(choices: ['', AllocationListHospitalScopeResolver::SCOPE_MY_HOSPITALS])]
        public ?string $hospitalScope = null,

        #[Assert\GreaterThan(0)]
        #[DatabaseIdRange]
        public ?int $hospital = null,

        #[Assert\Regex(pattern: '/^(my_hospitals|\d+)$/')]
        #[DatabaseIdRange]
        public ?string $hospitalFilter = null,

        #[Assert\Length(max: 32)]
        public ?string $createdFrom = null,

        #[Assert\Length(max: 32)]
        public ?string $createdUntil = null,

        #[Assert\Length(max: 32)]
        public ?string $createdToExclusive = null,
    ) {
    }

    public function resolvedHospitalFilter(): string
    {
        if (null !== $this->hospitalFilter && '' !== $this->hospitalFilter) {
            return $this->hospitalFilter;
        }

        if (AllocationListHospitalScopeResolver::SCOPE_MY_HOSPITALS === $this->hospitalScope) {
            if (null !== $this->hospital && $this->hospital > 0) {
                return (string) $this->hospital;
            }

            return AllocationListHospitalScopeResolver::SCOPE_MY_HOSPITALS;
        }

        return '';
    }

    /**
     * Number of active list filters for the filter button; the extension filters of other contexts come on top.
     */
    public function activeFilterCount(): int
    {
        $values = [
            // A link from an import opens the list with only importId set (#1871).
            $this->importId,
            $this->tier,
            $this->location,
            $this->size,
            $this->urgency,
            $this->indication,
            $this->secondaryIndication,
            $this->secondaryTransport,
            $this->department,
            $this->speciality,
            $this->assignment,
            $this->occasion,
            $this->departmentWasClosed,
            $this->closureAtAssignment,
            $this->transportType,
            $this->vehicleFilter(),
            $this->dispatchArea,
            $this->state,
            $this->requiresResus,
            $this->requiresCathlab,
            $this->isVentilated,
            $this->isShock,
            $this->isCPR,
            $this->isPregnant,
            $this->isWorkAccident,
            $this->isInfectious,
            $this->infection,
        ];
        $count = \count(array_filter($values, static fn (int|string|null $value): bool => null !== $value && '' !== $value));

        if ($this->hasCreatedAtRange()) {
            ++$count;
        }

        if ('' !== $this->resolvedHospitalFilter()) {
            ++$count;
        }

        return $count;
    }

    public function toListFilterCriteria(): AllocationListFilterCriteria
    {
        [$infectionPresence, $infectionId] = $this->resolveInfectionFilter();
        $createdAtRange = $this->createdAtRange();

        return new AllocationListFilterCriteria(
            importId: $this->importId,
            tier: $this->tier,
            location: $this->location,
            size: $this->size,
            urgency: $this->urgency,
            dispatchArea: $this->dispatchArea,
            state: $this->state,
            requiresResus: $this->requiresResus,
            requiresCathlab: $this->requiresCathlab,
            indication: $this->indication,
            secondaryIndication: $this->secondaryIndication,
            secondaryTransport: $this->secondaryTransport,
            isVentilated: $this->isVentilated,
            isShock: $this->isShock,
            isCPR: $this->isCPR,
            isPregnant: $this->isPregnant,
            isWorkAccident: $this->isWorkAccident,
            isInfectious: $infectionPresence,
            infection: $infectionId,
            department: $this->department,
            speciality: $this->speciality,
            assignment: $this->assignment,
            occasion: $this->occasion,
            departmentWasClosed: $this->departmentWasClosed,
            closureAtAssignment: $this->closureAtAssignment,
            transportType: $this->transportType,
            vehicle: $this->vehicleFilter(),
            createdFrom: $createdAtRange->from,
            createdToExclusive: $createdAtRange->toExclusive,
        );
    }

    /**
     * The vehicle filter value when it is valid (`any` or an offered vehicle type), otherwise null (ADR 054).
     */
    public function vehicleFilter(): ?string
    {
        return null !== VehicleFilterRule::fromQuery($this->vehicle) ? $this->vehicle : null;
    }

    public function createdFromDate(): ?string
    {
        return $this->createdAtRange()->fromDate;
    }

    public function createdUntilDate(): ?string
    {
        return $this->createdAtRange()->untilDate;
    }

    public function hasCreatedAtRange(): bool
    {
        return $this->createdAtRange()->isActive();
    }

    private function createdAtRange(): AllocationCreatedAtRange
    {
        return new AllocationCreatedAtRangeParser()->parse(
            $this->createdFrom,
            $this->createdUntil,
            $this->createdToExclusive,
        );
    }

    private function optionalTriStateInt(?string $value): ?int
    {
        if (null === $value || '' === $value) {
            return null;
        }

        if ('0' === $value) {
            return 0;
        }

        return '1' === $value ? 1 : null;
    }

    /**
     * @return array{0: ?int, 1: ?int}
     */
    private function resolveInfectionFilter(): array
    {
        $fromInfectionParam = OptionalRelationFilter::fromQuery($this->infection);
        if ($fromInfectionParam->isActive()) {
            return $fromInfectionParam->toPresenceAndId();
        }

        return OptionalRelationFilter::fromPresenceAndValue(
            match ($this->optionalTriStateInt($this->isInfectious)) {
                0 => false,
                1 => true,
                default => null,
            },
            null,
        )->toPresenceAndId();
    }
}
