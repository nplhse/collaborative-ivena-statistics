<?php

declare(strict_types=1);

namespace App\Allocation\Application\Contracts;

use App\Allocation\Domain\Entity\Assignment;
use App\Allocation\Domain\Entity\AssignmentAlias;
use App\Allocation\Domain\Entity\Department;
use App\Allocation\Domain\Entity\DepartmentAlias;
use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\District;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\IndicationGroup;
use App\Allocation\Domain\Entity\IndicationNormalized;
use App\Allocation\Domain\Entity\IndicationRaw;
use App\Allocation\Domain\Entity\Infection;
use App\Allocation\Domain\Entity\InfectionAlias;
use App\Allocation\Domain\Entity\Occasion;
use App\Allocation\Domain\Entity\OccasionAlias;
use App\Allocation\Domain\Entity\SecondaryTransport;
use App\Allocation\Domain\Entity\Speciality;
use App\Allocation\Domain\Entity\SpecialityAlias;
use App\Allocation\Domain\Entity\State;

/**
 * Loads whole tables of the reference catalog for its export, import and restore (ADR 009). The tables are small.
 */
interface ReferenceCatalogEntitiesInterface
{
    /**
     * @template T of Assignment|AssignmentAlias|InfectionAlias|OccasionAlias|Department|DepartmentAlias|DispatchArea|District|Hospital|IndicationGroup|IndicationNormalized|IndicationRaw|Infection|Occasion|SecondaryTransport|Speciality|SpecialityAlias|State
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    public function findAll(string $class): array;
}
