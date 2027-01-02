<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Encounter\Application\Contract\DepartmentCatalogInterface;
use App\Encounter\Contract\Assignment\EncounterHospitalLockInterface;
use App\Encounter\Contract\Display\RecordSection;
use App\Encounter\Contract\Display\RecordSectionReaderInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * Uses the core services of the encounter contract that a plugin calls instead of implementing (#2891). Nothing injects
 * this class, so it is public: otherwise the container drops it and the services that only plugins use.
 */
#[Autoconfigure(public: true)]
final readonly class InpatientStayCoreServices
{
    public function __construct(
        private RecordSectionReaderInterface $recordSections,
        private EncounterHospitalLockInterface $hospitalLock,
        private DepartmentCatalogInterface $departments,
    ) {
    }

    /**
     * @return list<RecordSection>
     */
    public function sectionsOf(int $encounterId, int $hospitalId): array
    {
        return $this->recordSections->visibleSections($encounterId, $hospitalId);
    }

    public function departmentId(string $name): ?int
    {
        return $this->departments->findByName($name)?->getId();
    }

    public function lockHospital(int $hospitalId): void
    {
        $this->hospitalLock->lock($hospitalId);
    }
}
