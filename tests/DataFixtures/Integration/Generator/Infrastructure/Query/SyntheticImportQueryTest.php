<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Integration\Generator\Infrastructure\Query;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\DataFixtures\Generator\Infrastructure\Query\SyntheticImportQuery;
use App\Import\Infrastructure\Factory\ImportFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * What the data generator reads about the imports it stored before (#2762).
 */
#[CoversClass(SyntheticImportQuery::class)]
#[ResetDatabase]
final class SyntheticImportQueryTest extends KernelTestCase
{
    use Factories;

    public function testFindsImportsByTheirFilePathMarker(): void
    {
        $north = HospitalFactory::createOne(['name' => 'North']);
        $south = HospitalFactory::createOne(['name' => 'South']);
        $first = ImportFactory::createOne(['hospital' => $north, 'filePath' => 'synthetic/scenario-a/north.csv', 'createdAt' => new \DateTimeImmutable('2026-03-01 08:00')]);
        $second = ImportFactory::createOne(['hospital' => $south, 'filePath' => 'synthetic/scenario-a/south.csv', 'createdAt' => new \DateTimeImmutable('2026-03-05 09:00')]);
        ImportFactory::createOne(['hospital' => $south, 'filePath' => 'uploads/south.csv']);

        $query = $this->query();

        self::assertTrue($query->hasImportMatching((int) $north->getId(), 'synthetic/scenario-a/%'));
        self::assertFalse($query->hasImportMatching((int) $north->getId(), 'synthetic/scenario-b/%'));
        self::assertSame([
            ['id' => (int) $first->getId(), 'hospital_id' => (int) $north->getId(), 'name' => 'North', 'day' => '2026-03-01'],
            ['id' => (int) $second->getId(), 'hospital_id' => (int) $south->getId(), 'name' => 'South', 'day' => '2026-03-05'],
        ], $query->importsMatching('synthetic/scenario-a/%'));
    }

    public function testAnImportWithAMatchingPathMarksTheMonthAsTaken(): void
    {
        $hospital = HospitalFactory::createOne();
        ImportFactory::createOne(['hospital' => $hospital, 'filePath' => 'synthetic/allocations-2026-03.csv']);
        $from = new \DateTimeImmutable('2026-03-01');
        $to = new \DateTimeImmutable('2026-04-01');

        $query = $this->query();

        self::assertTrue($query->hasMonthData((int) $hospital->getId(), 'synthetic/allocations-2026-03%', 'synthetic/closures-2026-03%', $from, $to));
        self::assertFalse($query->hasMonthData((int) $hospital->getId(), 'synthetic/allocations-2026-04%', 'synthetic/closures-2026-04%', $to, $to->modify('+1 month')));
    }

    public function testReadsTheDistinctUploadDays(): void
    {
        $hospital = HospitalFactory::createOne();
        ImportFactory::createOne(['hospital' => $hospital, 'createdAt' => new \DateTimeImmutable('2026-03-05 10:00')]);
        ImportFactory::createOne(['hospital' => $hospital, 'createdAt' => new \DateTimeImmutable('2026-03-01 08:00')]);
        $late = ImportFactory::createOne(['hospital' => $hospital, 'createdAt' => new \DateTimeImmutable('2026-03-01 18:00')]);

        $query = $this->query();

        self::assertSame(['2026-03-01', '2026-03-05'], $query->uploadDays(null));
        self::assertSame(['2026-03-01'], $query->uploadDays([(int) $late->getId()]));
    }

    public function testAHospitalWithoutDataHasNoNewestDate(): void
    {
        $hospital = HospitalFactory::createOne();

        self::assertNull($this->query()->newestDataAt((int) $hospital->getId()));
    }

    private function query(): SyntheticImportQuery
    {
        return self::getContainer()->get(SyntheticImportQuery::class);
    }
}
