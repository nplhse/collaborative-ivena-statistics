<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Repository;

use App\Allocation\Application\Hospital\ShortName\ShortNameSightingRecorderInterface;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalShortName;
use App\Allocation\Domain\Entity\HospitalShortNameSighting;
use App\Shared\Infrastructure\Audit\AuditContext;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ShortNameSightingRecorder implements ShortNameSightingRecorderInterface
{
    public function __construct(
        private HospitalShortNameRepository $shortNames,
        private HospitalShortNameSightingRepository $sightings,
        private EntityManagerInterface $entityManager,
        private AuditContext $auditContext,
    ) {
    }

    #[\Override]
    public function record(int $hospitalId, array $nameRows, bool $addToExisting): void
    {
        $hospital = $this->entityManager->find(Hospital::class, $hospitalId);
        if (!$hospital instanceof Hospital) {
            return;
        }

        foreach ($nameRows as $name => $rows) {
            $this->recordName($hospital, (string) $name, $rows, $addToExisting);
        }

        $this->auditContext->beginIntent('hospital.short_names.found');
        try {
            $this->entityManager->flush();
        } finally {
            $this->auditContext->endIntent();
        }
    }

    private function recordName(Hospital $hospital, string $name, int $rows, bool $addToExisting): void
    {
        $shortName = $this->shortNames->findOneBy(['normalizedName' => HospitalShortName::normalize($name)]);
        if (!$shortName instanceof HospitalShortName) {
            $shortName = new HospitalShortName($name);
            $this->entityManager->persist($shortName);
            $this->entityManager->persist(new HospitalShortNameSighting($shortName, $hospital, 1, $rows));

            return;
        }

        $sighting = $this->sightings->findOneBy(['shortName' => $shortName, 'hospital' => $hospital]);
        if (!$sighting instanceof HospitalShortNameSighting) {
            $this->entityManager->persist(new HospitalShortNameSighting($shortName, $hospital, 1, $rows));
        } elseif ($addToExisting) {
            $sighting->addImport($rows);
        }
    }
}
