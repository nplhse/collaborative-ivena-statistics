<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Unit\Infrastructure;

use App\Plugin\Contract\PersonalDataKind;
use App\Plugin\Contract\PluginDataTable;
use App\Plugin\Infrastructure\PluginDataTables;
use App\Plugin\Infrastructure\RemovedPluginDataTables;
use PHPUnit\Framework\TestCase;

final class RemovedPluginDataTablesTest extends TestCase
{
    public function testAStoredTableReadsBackAsTheDeclaredOne(): void
    {
        $tables = [
            PluginDataTable::withHospital('acme_case', 'clinic_id', ['created_by_id' => PersonalDataKind::DataPreparationDecision], 'Acme\Entity\AcmeCase'),
            PluginDataTable::onParent('acme_item', 'acme_case', 'case_id'),
        ];

        foreach ($tables as $table) {
            self::assertEquals($table, RemovedPluginDataTables::denormalize(PluginDataTables::normalize($table)));
        }
    }

    public function testAnEntryWithoutHospitalColumnOrParentIsNoTable(): void
    {
        self::assertNull(RemovedPluginDataTables::denormalize(['table' => 'acme_case', 'hospital_column' => null, 'parent_table' => null]));
        self::assertNull(RemovedPluginDataTables::denormalize(['hospital_column' => 'hospital_id']));
    }
}
