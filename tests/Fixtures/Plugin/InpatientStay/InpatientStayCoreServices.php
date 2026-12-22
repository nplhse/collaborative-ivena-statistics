<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Encounter\Contract\Assignment\EncounterHospitalLockInterface;
use App\Encounter\Contract\Display\RecordSection;
use App\Encounter\Contract\Display\RecordSectionReaderInterface;

/**
 * Uses the core services of the encounter contract that a plugin calls instead of implementing (#2891).
 */
final readonly class InpatientStayCoreServices
{
    public function __construct(
        private RecordSectionReaderInterface $recordSections,
        private EncounterHospitalLockInterface $hospitalLock,
    ) {
    }

    /**
     * @return list<RecordSection>
     */
    public function sectionsOf(int $encounterId, int $hospitalId): array
    {
        return $this->recordSections->visibleSections($encounterId, $hospitalId);
    }

    public function lockHospital(int $hospitalId): void
    {
        $this->hospitalLock->lock($hospitalId);
    }
}
