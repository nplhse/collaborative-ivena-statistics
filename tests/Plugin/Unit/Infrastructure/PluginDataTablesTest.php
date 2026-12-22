<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Unit\Infrastructure;

use App\Plugin\Infrastructure\PluginDataTables;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayTestBundle;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;

final class PluginDataTablesTest extends TestCase
{
    public function testThePersonColumnsOfEachPluginAreItsPersonalDataReferences(): void
    {
        $tables = new PluginDataTables(['FrameworkBundle' => FrameworkBundle::class, 'InpatientStayTestBundle' => InpatientStayTestBundle::class]);

        self::assertSame(['inpatient_stay' => ['test_visit.decided_by_id' => 'encounter_decisions']], $tables->personalDataReferences());
    }

    public function testTheStoredFormNamesEveryPartOfATable(): void
    {
        $tables = new PluginDataTables(['InpatientStayTestBundle' => InpatientStayTestBundle::class]);

        self::assertSame(['inpatient_stay' => [
            ['table' => 'test_inpatient_stay', 'hospital_column' => 'hospital_id', 'parent_table' => null, 'parent_column' => null, 'person_columns' => [], 'audited_entity' => null],
            ['table' => 'test_visit', 'hospital_column' => 'hospital_id', 'parent_table' => null, 'parent_column' => null, 'person_columns' => ['decided_by_id' => 'encounter_decisions'], 'audited_entity' => null],
        ]], $tables->normalized());
    }
}
