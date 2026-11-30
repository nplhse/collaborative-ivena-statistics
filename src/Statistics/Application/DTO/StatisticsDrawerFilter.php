<?php

declare(strict_types=1);

namespace App\Statistics\Application\DTO;

final readonly class StatisticsDrawerFilter
{
    public function __construct(
        public ?int $gender = null,
        public ?int $urgency = null,
        public ?string $ageGroup = null,
        public ?int $department = null,
        public ?int $speciality = null,
        public ?bool $requiresResus = null,
        public ?bool $requiresCathlab = null,
        public ?bool $isVentilated = null,
        public ?bool $isShock = null,
        public ?bool $isCpr = null,
        public ?bool $isPregnant = null,
        public ?bool $isWorkAccident = null,
        public ?bool $isInfectious = null,
        public ?int $infection = null,
        public ?bool $departmentWasClosed = null,
    ) {
    }

    /**
     * The same filter restricted to assignments to closed departments (or to regular ones).
     */
    public function withDepartmentWasClosed(bool $departmentWasClosed): self
    {
        return new self(
            gender: $this->gender,
            urgency: $this->urgency,
            ageGroup: $this->ageGroup,
            department: $this->department,
            speciality: $this->speciality,
            requiresResus: $this->requiresResus,
            requiresCathlab: $this->requiresCathlab,
            isVentilated: $this->isVentilated,
            isShock: $this->isShock,
            isCpr: $this->isCpr,
            isPregnant: $this->isPregnant,
            isWorkAccident: $this->isWorkAccident,
            isInfectious: $this->isInfectious,
            infection: $this->infection,
            departmentWasClosed: $departmentWasClosed,
        );
    }

    /**
     * The query keys a page reads this filter from (StatisticsDrawerFilterFactory), e.g. for links from the monthly
     * report that keep its filter.
     *
     * @return array<string, int|string>
     */
    public function toQueryParams(): array
    {
        $params = [
            'gender' => $this->gender,
            'urgency' => $this->urgency,
            'age_group' => $this->ageGroup,
            'department' => $this->department,
            'speciality' => $this->speciality,
            'requiresResus' => $this->flag($this->requiresResus),
            'requiresCathlab' => $this->flag($this->requiresCathlab),
            'isVentilated' => $this->flag($this->isVentilated),
            'isShock' => $this->flag($this->isShock),
            'isCPR' => $this->flag($this->isCpr),
            'isPregnant' => $this->flag($this->isPregnant),
            'isWorkAccident' => $this->flag($this->isWorkAccident),
            // A single infection implies "infectious", so the id alone carries both.
            'isInfectious' => null === $this->infection ? $this->flag($this->isInfectious) : null,
            'infection' => $this->infection,
            'departmentWasClosed' => $this->flag($this->departmentWasClosed),
        ];

        return array_filter($params, static fn (int|string|null $value): bool => null !== $value);
    }

    public function isActive(): bool
    {
        return null !== $this->gender
            || null !== $this->urgency
            || null !== $this->ageGroup
            || null !== $this->department
            || null !== $this->speciality
            || null !== $this->requiresResus
            || null !== $this->requiresCathlab
            || null !== $this->isVentilated
            || null !== $this->isShock
            || null !== $this->isCpr
            || null !== $this->isPregnant
            || null !== $this->isWorkAccident
            || null !== $this->isInfectious
            || null !== $this->infection
            || null !== $this->departmentWasClosed;
    }

    private function flag(?bool $value): ?int
    {
        return null === $value ? null : (int) $value;
    }
}
