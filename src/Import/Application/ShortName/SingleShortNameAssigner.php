<?php

declare(strict_types=1);

namespace App\Import\Application\ShortName;

use App\Allocation\Application\Hospital\ShortName\ShortNameMatcher;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalShortName;
use App\Allocation\Domain\Entity\HospitalShortNameSighting;
use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\Allocation\Infrastructure\Repository\HospitalShortNameRepository;
use App\Allocation\Infrastructure\Repository\HospitalShortNameSightingRepository;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\ValueObject\ImportShortNameReport;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Assigns the only short name of a file to the hospital of the import when the name belongs to no hospital yet
 * (#3404, ADR 055). Files with several names and names that do not fit the hospital are left to the row check.
 */
final readonly class SingleShortNameAssigner
{
    private const int MAX_LENGTH = 255;

    public function __construct(
        private HospitalShortNameRepository $shortNames,
        private HospitalShortNameSightingRepository $sightings,
        private HospitalRepository $hospitals,
        private ShortNameMatcher $matcher,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Notes the assignment on the import. Nothing is flushed: the caller commits it as part of its run.
     *
     * @param iterable<array<string, string>> $rows
     *
     * @return bool whether a name was assigned
     */
    public function assign(Import $import, iterable $rows): bool
    {
        $hospital = $import->getHospital();
        $hospitalId = $hospital?->getId();
        if (!$hospital instanceof Hospital || null === $hospitalId) {
            return false;
        }

        $hospitalByName = $this->shortNames->findHospitalIdsByNormalizedName();
        [$name, $rowCount] = $this->onlyUnassignedName($rows, $hospitalByName) ?? [null, 0];
        if (null === $name || mb_strlen($name) > self::MAX_LENGTH) {
            return false;
        }

        $match = $this->matcher->match($name, $this->hospitals->findIdNameMap(), [$hospitalId]);
        if (!$match->acceptsOnlyNameOf($hospitalId, \in_array($hospitalId, $hospitalByName, true))) {
            return false;
        }

        $shortName = $this->shortNames->findOneBy(['normalizedName' => HospitalShortName::normalize($name)]) ?? new HospitalShortName($name);
        $shortName->setHospital($hospital);
        $this->entityManager->persist($shortName);
        $this->storeSighting($shortName, $hospital, $rowCount);
        $import->applyShortNameReport(new ImportShortNameReport(assignedName: $shortName->getName()));

        return true;
    }

    /** Where the name was found: without it, a released name is not offered in the hospital settings. */
    private function storeSighting(HospitalShortName $shortName, Hospital $hospital, int $rowCount): void
    {
        $known = null !== $shortName->getId()
            && $this->sightings->findOneBy(['shortName' => $shortName, 'hospital' => $hospital]) instanceof HospitalShortNameSighting;
        if (!$known) {
            $this->entityManager->persist(new HospitalShortNameSighting($shortName, $hospital, 1, $rowCount));
        }
    }

    /**
     * Stops at the first name that has a hospital, so a usual file is not read a second time.
     *
     * @param iterable<array<string, string>> $rows
     * @param array<string, int|null>         $hospitalByName
     *
     * @return array{string, int}|null the name and its rows
     */
    private function onlyUnassignedName(iterable $rows, array $hospitalByName): ?array
    {
        $only = null;
        $rowCount = 0;
        foreach ($rows as $row) {
            $name = trim($row[ShortNameRowCheck::COLUMN] ?? '');
            if ('' === $name) {
                continue;
            }

            $key = HospitalShortName::normalize($name);
            if (isset($hospitalByName[$key]) || (null !== $only && HospitalShortName::normalize($only) !== $key)) {
                return null;
            }

            $only ??= $name;
            ++$rowCount;
        }

        return null === $only ? null : [$only, $rowCount];
    }
}
