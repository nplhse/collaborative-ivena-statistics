<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Integration\SampleData;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\DataFixtures\SampleData\Application\Event\SampleDataGenerated;
use App\DataFixtures\SampleData\Infrastructure\Query\SampleDataHospitalsQuery;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Plugins extend the sample data of the application (ADR 061), with the test bundles `HospitalNotes` and `InpatientStay`.
 */
final class PluginSampleDataTest extends DatabaseKernelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        UserFactory::createOne();
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        AssignmentFactory::createOne();
        DepartmentFactory::createOne();
        SpecialityFactory::createOne();
        IndicationRawFactory::createOne();
    }

    public function testAHospitalWithRealImportsInThePeriodIsLeftOut(): void
    {
        $synthetic = $this->hospital('Only synthetic', ['2026-09-10', '2026-10-05']);
        ImportFactory::createOne(['hospital' => $synthetic, 'filePath' => 'synthetic/encounters/seed-740/export.csv']);
        $later = $this->hospital('Upload after the period', ['2026-09-12']);
        $this->upload($later, '2026-11-01', '2026-11-30');
        $overlapping = $this->hospital('Upload in the period', ['2026-08-01']);
        $this->upload($overlapping, '2026-10-05', '2026-11-30');
        $unknown = $this->hospital('Upload without a period', ['2026-09-15']);
        $this->upload($unknown, null, null);

        $found = self::getContainer()->get(SampleDataHospitalsQuery::class)->find();

        self::assertSame([(int) $synthetic->getId(), (int) $later->getId()], $found->hospitalIds);
        self::assertSame(['Upload in the period', 'Upload without a period'], $found->skipped);
        self::assertSame('2026-09-10', $found->firstDay?->format('Y-m-d'), 'the period of the hospitals that are left');
        self::assertSame('2026-10-05', $found->lastDay?->format('Y-m-d'));
    }

    public function testTwoPluginsExtendTheSameSampleDataAndCompleteItWithoutDuplicates(): void
    {
        $days = array_map(static fn (int $day): string => sprintf('2026-09-%02d', $day), range(1, 30));
        $hospital = $this->hospital('North', $days);
        $other = $this->hospital('Not in the event', $days);
        $event = new SampleDataGenerated([(int) $hospital->getId()], new \DateTimeImmutable('2026-09-01'), new \DateTimeImmutable('2026-09-20'), 'minimal', 740, $output = new BufferedOutput());
        $events = self::getContainer()->get(EventDispatcherInterface::class);
        $connection = self::getContainer()->get(Connection::class);

        $events->dispatch($event);

        $notes = $this->notes();
        $stays = $this->stays();
        self::assertCount(2, $notes);
        self::assertGreaterThan(1, \count($stays));
        self::assertLessThan(20, \count($stays), 'only a part of the allocations');
        self::assertSame([(int) $hospital->getId()], array_values(array_unique(array_column([...$notes, ...$stays], 'hospital_id'))), 'nothing for '.$other->getName());
        self::assertLessThan('2026-09-21', max(array_column($stays, 'admitted_at')), 'nothing after the period');
        self::assertStringContainsString('Hospital notes: 2 created.', $output->fetch());

        // An interrupted run: one record of each plugin is missing.
        $connection->executeStatement('DELETE FROM test_hospital_note WHERE id = (SELECT MIN(id) FROM test_hospital_note)');
        $connection->executeStatement('DELETE FROM test_inpatient_stay WHERE id = (SELECT MIN(id) FROM test_inpatient_stay)');
        $events->dispatch($event);
        self::assertSame($notes, $this->notes());
        self::assertSame($stays, $this->stays());
        self::assertStringContainsString('Inpatient stays: 1 created.', $output->fetch());
    }

    /**
     * @param list<string> $days one synthetic allocation on each day
     */
    private function hospital(string $name, array $days): Hospital
    {
        $hospital = HospitalFactory::createOne(['name' => $name]);
        $import = ImportFactory::createOne(['hospital' => $hospital, 'filePath' => sprintf('synthetic/allocations/%s.csv', $name)]);
        foreach ($days as $day) {
            AllocationFactory::createOne([
                'hospital' => $hospital,
                'import' => $import,
                'age' => 60,
                'createdAt' => new \DateTimeImmutable($day.' 10:00'),
                'arrivalAt' => new \DateTimeImmutable($day.' 10:20'),
            ]);
        }

        return $hospital;
    }

    private function upload(Hospital $hospital, ?string $from, ?string $to): void
    {
        ImportFactory::createOne([
            'hospital' => $hospital,
            'filePath' => '2026/11/upload.csv',
            'exportStartsAt' => null === $from ? null : new \DateTimeImmutable($from),
            'exportEndsAt' => null === $to ? null : new \DateTimeImmutable($to),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function notes(): array
    {
        return self::getContainer()->get(Connection::class)->fetchAllAssociative('SELECT hospital_id, note FROM test_hospital_note ORDER BY hospital_id, note');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function stays(): array
    {
        return self::getContainer()->get(Connection::class)->fetchAllAssociative('SELECT hospital_id, stay_fingerprint, admitted_at, discharged_at FROM test_inpatient_stay ORDER BY stay_fingerprint');
    }
}
