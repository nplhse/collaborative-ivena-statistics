<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Infrastructure\Query;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Import\Application\Repair\LostLineBreakField;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\Query\LostLineBreakTextQuery;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;

/**
 * The SQL of the lost line break repair (#1006): which imports it looks at, how it counts stored values and which
 * rows it rewrites. Closure remarks serve as the example field.
 */
final class LostLineBreakTextQueryTest extends DatabaseKernelTestCase
{
    public function testImportsOfOneTypeAreListedInIdOrderWithTheirHospital(): void
    {
        $hospital = HospitalFactory::createOne(['name' => 'Klinikum Nord']);
        $first = $this->import(ImportType::CLOSURE, $hospital);
        $this->import(ImportType::ALLOCATION, $hospital);
        $second = $this->import(ImportType::CLOSURE, $hospital);

        $imports = $this->query()->imports(ImportType::CLOSURE, null);

        self::assertSame([
            ['id' => (int) $first->getId(), 'type' => 'Closure', 'file_path' => 'var/imports/closure.csv', 'hospital' => 'Klinikum Nord'],
            ['id' => (int) $second->getId(), 'type' => 'Closure', 'file_path' => 'var/imports/closure.csv', 'hospital' => 'Klinikum Nord'],
        ], $imports);
    }

    public function testAnImportIdLimitsTheListToThatImport(): void
    {
        $hospital = HospitalFactory::createOne();
        $this->import(ImportType::CLOSURE, $hospital);
        $chosen = $this->import(ImportType::CLOSURE, $hospital);

        $imports = $this->query()->imports(null, (int) $chosen->getId());

        self::assertSame([(int) $chosen->getId()], array_column($imports, 'id'));
    }

    public function testValuesAreCountedPerStoredValueOfTheImportOnly(): void
    {
        $hospital = HospitalFactory::createOne();
        $import = $this->import(ImportType::CLOSURE, $hospital);
        $other = $this->import(ImportType::CLOSURE, $hospital);
        $this->interval($import, $hospital, 'ab c');
        $this->interval($import, $hospital, 'ab c');
        $this->interval($import, $hospital, 'Zeile einsZeile zwei');
        $this->interval($other, $hospital, 'ab c');

        $counts = $this->query()->countByValue(LostLineBreakField::ClosureRemark, (int) $import->getId(), ['ab c', 'Zeile einsZeile zwei', 'fehlt']);

        // GROUP BY gives no order, so the map is compared without it.
        self::assertEquals(['ab c' => 2, 'Zeile einsZeile zwei' => 1], $counts);
    }

    public function testNoValuesAreCountedWithoutAQuery(): void
    {
        $counts = $this->query()->countByValue(LostLineBreakField::ClosureRemark, 1, []);

        self::assertSame([], $counts);
    }

    public function testReplaceRewritesTheMatchingRowsOfTheImportOnly(): void
    {
        $hospital = HospitalFactory::createOne();
        $import = $this->import(ImportType::CLOSURE, $hospital);
        $other = $this->import(ImportType::CLOSURE, $hospital);
        $this->interval($import, $hospital, 'Zeile einsZeile zwei');
        $this->interval($import, $hospital, 'bleibt');
        $this->interval($other, $hospital, 'Zeile einsZeile zwei');

        $changed = $this->query()->replace(LostLineBreakField::ClosureRemark, (int) $import->getId(), 'Zeile einsZeile zwei', "Zeile eins\nZeile zwei");

        self::assertSame(1, $changed);
        self::assertSame(["Zeile eins\nZeile zwei", 'bleibt'], $this->remarks($import));
        self::assertSame(['Zeile einsZeile zwei'], $this->remarks($other));
    }

    private function query(): LostLineBreakTextQuery
    {
        return self::getContainer()->get(LostLineBreakTextQuery::class);
    }

    private function import(ImportType $type, Hospital $hospital): Import
    {
        $filePath = ImportType::CLOSURE === $type ? 'var/imports/closure.csv' : 'var/imports/allocation.csv';

        return ImportFactory::createOne(['type' => $type, 'hospital' => $hospital, 'filePath' => $filePath]);
    }

    private function interval(Import $import, Hospital $hospital, string $remark): void
    {
        self::getContainer()->get(Connection::class)->insert('closure_interval', [
            'import_id' => $import->getId(),
            'hospital_id' => $hospital->getId(),
            'speciality_id' => SpecialityFactory::randomOrCreate()->getId(),
            'department_id' => DepartmentFactory::randomOrCreate()->getId(),
            'starts_at' => '2025-06-01 08:00:00',
            'ends_at' => '2025-06-01 10:00:00',
            'care_level' => 'emergency',
            'reason' => 'emergency_department_overload',
            'facility_kind' => 'clinic',
            'remark' => $remark,
            'source_recorded_at' => '2025-06-01 08:00:00',
            'source_changed_at' => '2025-06-01 08:00:00',
        ]);
    }

    /**
     * @return list<mixed>
     */
    private function remarks(Import $import): array
    {
        return self::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT remark FROM closure_interval WHERE import_id = :id ORDER BY id',
            ['id' => $import->getId()],
        );
    }
}
