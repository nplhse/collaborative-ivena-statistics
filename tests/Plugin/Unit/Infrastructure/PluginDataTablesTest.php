<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Unit\Infrastructure;

use App\Plugin\Infrastructure\PluginDataTables;
use App\Plugin\Infrastructure\RemovedPluginDataTables;
use App\Plugin\Infrastructure\Repository\RegisteredPluginRepository;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayTestBundle;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;

final class PluginDataTablesTest extends TestCase
{
    public function testThePersonColumnsOfEachPluginAreItsPersonalDataReferences(): void
    {
        self::assertSame(
            ['inpatient_stay' => ['test_visit.decided_by_id' => 'encounter_decisions'], 'minimal' => []],
            PluginDataTables::references(['inpatient_stay' => InpatientStayTestBundle::dataTables(), 'minimal' => []]),
        );
    }

    public function testTheStoredFormNamesEveryPartOfATable(): void
    {
        $tables = $this->tables(['FrameworkBundle' => FrameworkBundle::class, 'InpatientStayTestBundle' => InpatientStayTestBundle::class]);

        self::assertSame(['inpatient_stay' => [
            ['table' => 'test_inpatient_stay', 'hospital_column' => 'hospital_id', 'parent_table' => null, 'parent_column' => null, 'person_columns' => [], 'audited_entity' => null],
            ['table' => 'test_visit', 'hospital_column' => 'hospital_id', 'parent_table' => null, 'parent_column' => null, 'person_columns' => ['decided_by_id' => 'encounter_decisions'], 'audited_entity' => null],
        ]], $tables->normalized());
    }

    /**
     * @param array<string, class-string> $bundles
     */
    private function tables(array $bundles): PluginDataTables
    {
        return new PluginDataTables($bundles, new RemovedPluginDataTables($bundles, new RegisteredPluginRepository($this->createStub(ManagerRegistry::class)), $this->createStub(Connection::class)));
    }
}
