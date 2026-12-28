<?php

declare(strict_types=1);

namespace App\Allocation\Application\Hospital\ShortName;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalShortName;
use App\Allocation\Domain\Entity\HospitalShortNameSighting;
use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\Allocation\Infrastructure\Repository\HospitalShortNameRepository;
use App\Allocation\Infrastructure\Repository\HospitalShortNameSightingRepository;
use App\Shared\Infrastructure\Audit\AuditContext;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Stores the short names found in stored import files (#2646, ADR 055). New names are assigned when the matcher
 * finds a clear hospital, or when they are the only name in the files of one hospital and fit it (#3404), and stay
 * unassigned otherwise; names assigned before keep their hospital. The sightings of every name found are replaced by the
 * counts of this run.
 */
final readonly class HospitalShortNameBackfill
{
    public function __construct(
        private ShortNameMatcher $matcher,
        private HospitalRepository $hospitalRepository,
        private HospitalShortNameRepository $shortNameRepository,
        private HospitalShortNameSightingRepository $sightingRepository,
        private EntityManagerInterface $entityManager,
        private AuditContext $auditContext,
    ) {
    }

    /**
     * @param iterable<ShortNameObservation> $observations
     *
     * @return list<ShortNameBackfillEntry> by name
     */
    public function run(iterable $observations, bool $write): array
    {
        /** @var array<string, array{name: string, rows: int, byHospital: array<int, array{imports: int, rows: int}>}> $byName */
        $byName = [];
        foreach ($observations as $observation) {
            $key = HospitalShortName::normalize($observation->name);
            if ('' === $key) {
                continue;
            }

            $entry = $byName[$key] ?? ['name' => trim($observation->name), 'rows' => 0, 'byHospital' => []];
            $current = $entry['byHospital'][$observation->hospitalId] ?? ['imports' => 0, 'rows' => 0];
            $entry['byHospital'][$observation->hospitalId] = [
                'imports' => $current['imports'] + $observation->importCount,
                'rows' => $current['rows'] + $observation->rowCount,
            ];
            $entry['rows'] += $observation->rowCount;
            $byName[$key] = $entry;
        }

        $catalog = $this->hospitalRepository->findIdNameMap();
        $existingNames = $this->shortNameRepository->findAllByNormalizedName();
        $existingSightings = $write ? $this->sightingRepository->findAllByKey() : [];

        $nameCounts = [];
        foreach ($byName as $entry) {
            foreach (array_keys($entry['byHospital']) as $hospitalId) {
                $nameCounts[$hospitalId] = ($nameCounts[$hospitalId] ?? 0) + 1;
            }
        }
        $hospitalsWithNames = [];
        foreach ($existingNames as $existingName) {
            $hospitalsWithNames[(int) $existingName->getHospital()?->getId()] = true;
        }

        $report = [];
        foreach ($byName as $key => $entry) {
            $match = $this->matcher->match($entry['name'], $catalog, array_keys($entry['byHospital']));
            $existing = $existingNames[$key] ?? null;
            $hospitalId = $existing instanceof HospitalShortName
                ? $existing->getHospital()?->getId()
                : $match->assignedHospitalId();

            // #3404: the same rule as for the only name of an imported file.
            $foundIn = 1 === \count($entry['byHospital']) ? array_key_first($entry['byHospital']) : null;
            $assignedAsOnlyName = null === $hospitalId
                && null !== $foundIn
                && 1 === $nameCounts[$foundIn]
                && $match->acceptsOnlyNameOf($foundIn, isset($hospitalsWithNames[$foundIn]));
            if ($assignedAsOnlyName) {
                $hospitalId = $foundIn;
            }

            if ($write) {
                $shortName = $existing ?? $this->create($entry['name'], $hospitalId);
                if (null !== $hospitalId && !$shortName->getHospital() instanceof Hospital) {
                    $shortName->setHospital($this->hospital($hospitalId));
                }
                $this->replaceSightings($shortName, $entry['byHospital'], $existingSightings);
            }

            $report[] = new ShortNameBackfillEntry(
                name: $existing?->getName() ?? $entry['name'],
                match: $match,
                existing: $existing instanceof HospitalShortName,
                assignedAsOnlyName: $assignedAsOnlyName,
                hospitalId: $hospitalId,
                rowsByHospital: array_map(static fn (array $counts): int => $counts['rows'], $entry['byHospital']),
            );
        }

        if ($write) {
            $this->auditContext->beginIntent('hospital.short_names.backfilled');
            try {
                $this->entityManager->flush();
            } finally {
                $this->auditContext->endIntent();
            }
        }

        usort($report, static fn (ShortNameBackfillEntry $a, ShortNameBackfillEntry $b): int => strcmp(mb_strtolower($a->name), mb_strtolower($b->name)));

        return $report;
    }

    private function create(string $name, ?int $hospitalId): HospitalShortName
    {
        $hospital = null === $hospitalId ? null : $this->hospital($hospitalId);
        $shortName = new HospitalShortName($name, $hospital);
        $this->entityManager->persist($shortName);

        return $shortName;
    }

    /**
     * @param array<int, array{imports: int, rows: int}> $byHospital
     * @param array<string, HospitalShortNameSighting>   $existingSightings
     */
    private function replaceSightings(HospitalShortName $shortName, array $byHospital, array $existingSightings): void
    {
        $shortNameId = $shortName->getId();
        foreach ($byHospital as $hospitalId => $counts) {
            $sighting = null === $shortNameId ? null : ($existingSightings[\sprintf('%d:%d', $shortNameId, $hospitalId)] ?? null);
            if ($sighting instanceof HospitalShortNameSighting) {
                $sighting->replaceCounts($counts['imports'], $counts['rows']);
                continue;
            }

            $this->entityManager->persist(new HospitalShortNameSighting(
                $shortName,
                $this->hospital($hospitalId),
                $counts['imports'],
                $counts['rows'],
            ));
        }
    }

    private function hospital(int $hospitalId): Hospital
    {
        return $this->entityManager->getReference(Hospital::class, $hospitalId)
            ?? throw new \LogicException(\sprintf('No reference for hospital %d.', $hospitalId));
    }
}
