<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Application\Hospital\ShortName;

use App\Allocation\Application\Hospital\ShortName\HospitalShortNameBackfill;
use App\Allocation\Application\Hospital\ShortName\ShortNameBackfillEntry;
use App\Allocation\Application\Hospital\ShortName\ShortNameMatchOutcome;
use App\Allocation\Application\Hospital\ShortName\ShortNameObservation;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalShortName;
use App\Allocation\Domain\Entity\HospitalShortNameSighting;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Backfill of the short names (#2646) with an invented catalog: "Klinikum Nord" (A) and "Kreiskrankenhaus Süd" (B).
 */
#[ResetDatabase]
final class HospitalShortNameBackfillTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private HospitalShortNameBackfill $backfill;

    private int $nord;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->backfill = self::getContainer()->get(HospitalShortNameBackfill::class);
        $this->nord = $this->hospital('Klinikum Nord');
        $this->hospital('Kreiskrankenhaus Süd');
    }

    public function testDryRunReportsTheDecisionsAndStoresNothing(): void
    {
        $report = $this->byName($this->backfill->run($this->observations(), write: false));

        // {kh, nord} vs {klinikum, nord}: 2·1/(2+2) = 0.5, no word shared with B.
        self::assertSame(ShortNameMatchOutcome::Assigned, $report['KH Nord']->match->outcome);
        self::assertSame($this->nord, $report['KH Nord']->hospitalId);
        self::assertSame([$this->nord => 300], $report['KH Nord']->rowsByHospital);
        // B's catalog name, found only in A's files.
        self::assertNull($report['Kreiskrankenhaus Süd']->hospitalId);
        self::assertTrue($report['Kreiskrankenhaus Süd']->isCatalogConflict());
        self::assertSame(ShortNameMatchOutcome::NotSimilar, $report['Klinik am See']->match->outcome);
        self::assertSame(0, $this->entityManager->getRepository(HospitalShortName::class)->count([]));
    }

    public function testForceStoresNamesAndSightings(): void
    {
        $this->backfill->run($this->observations(), write: true);

        $this->entityManager->clear();
        self::assertSame($this->nord, $this->stored('kh nord')->getHospital()?->getId());
        self::assertNull($this->stored('kreiskrankenhaus süd')->getHospital());
        self::assertNull($this->stored('klinik am see')->getHospital());
        $sighting = $this->entityManager->getRepository(HospitalShortNameSighting::class)->findOneBy(['shortName' => $this->stored('kh nord')]);
        self::assertSame([2, 300], [$sighting?->getImportCount(), $sighting?->getRowCount()]);
    }

    public function testRunningAgainKeepsAssignmentsAndReplacesCounts(): void
    {
        $this->backfill->run($this->observations(), write: true);
        $this->stored('kreiskrankenhaus süd')->setHospital($this->entityManager->getReference(Hospital::class, $this->nord));
        $this->entityManager->flush();

        $report = $this->byName($this->backfill->run([new ShortNameObservation($this->nord, 'Kreiskrankenhaus Süd', 3, 15)], write: true));

        self::assertTrue($report['Kreiskrankenhaus Süd']->existing);
        self::assertSame($this->nord, $report['Kreiskrankenhaus Süd']->hospitalId);
        $this->entityManager->clear();
        self::assertSame($this->nord, $this->stored('kreiskrankenhaus süd')->getHospital()?->getId());
        $sighting = $this->entityManager->getRepository(HospitalShortNameSighting::class)->findOneBy(['shortName' => $this->stored('kreiskrankenhaus süd')]);
        self::assertSame([3, 15], [$sighting?->getImportCount(), $sighting?->getRowCount()]);
    }

    public function testTheOnlyNameOfAHospitalIsAssignedAlsoWhenItWasStoredUnassigned(): void
    {
        $west = $this->hospital('Haus West');
        $this->entityManager->persist(new HospitalShortName('Klinik am See'));
        $this->entityManager->flush();

        // "Praxis Ost" is in the files of two hospitals, so it says nothing about either.
        $report = $this->byName($this->backfill->run([
            new ShortNameObservation($this->nord, 'Klinik am See', 1, 5),
            new ShortNameObservation($west, 'Praxis Ost', 1, 3),
            new ShortNameObservation($this->hospital('Haus Mitte'), 'Praxis Ost', 1, 2),
        ], write: true));

        self::assertTrue($report['Klinik am See']->assignedAsOnlyName);
        self::assertNull($report['Praxis Ost']->hospitalId);
        $this->entityManager->clear();
        self::assertSame($this->nord, $this->stored('klinik am see')->getHospital()?->getId());
        self::assertNull($this->stored('praxis ost')->getHospital());
    }

    /**
     * @return list<ShortNameObservation>
     */
    private function observations(): array
    {
        return [
            new ShortNameObservation($this->nord, 'KH Nord', 2, 300),
            new ShortNameObservation($this->nord, 'Kreiskrankenhaus Süd', 1, 10),
            new ShortNameObservation($this->nord, 'Klinik am See', 1, 5),
        ];
    }

    /**
     * @param list<ShortNameBackfillEntry> $entries
     *
     * @return array<string, ShortNameBackfillEntry>
     */
    private function byName(array $entries): array
    {
        return array_column(array_map(static fn (ShortNameBackfillEntry $entry): array => ['name' => $entry->name, 'entry' => $entry], $entries), 'entry', 'name');
    }

    private function stored(string $normalizedName): HospitalShortName
    {
        $shortName = $this->entityManager->getRepository(HospitalShortName::class)->findOneBy(['normalizedName' => $normalizedName]);
        self::assertInstanceOf(HospitalShortName::class, $shortName);

        return $shortName;
    }

    private function hospital(string $name): int
    {
        return (int) HospitalFactory::createOne([
            'name' => $name,
            'createdBy' => UserFactory::createOne(),
            'state' => StateFactory::createOne(),
            'dispatchArea' => DispatchAreaFactory::createOne(),
        ])->getId();
    }
}
