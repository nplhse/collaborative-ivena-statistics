<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Unit\Infrastructure\HospitalDataRemoval;

use App\Plugin\Contract\PluginDataTable;
use App\Plugin\Infrastructure\HospitalDataRemoval\RemovedPluginHospitalDataParticipant;
use PHPUnit\Framework\TestCase;

final class RemovedPluginHospitalDataParticipantTest extends TestCase
{
    public function testATableWithHospitalColumnIsSelectedByIt(): void
    {
        $case = PluginDataTable::withHospital('acme_case', 'clinic_id');

        self::assertSame('FROM "acme_case" t0 WHERE t0."clinic_id" = :hospital', $this->from($case, [$case]));
    }

    public function testAChildIsJoinedToItsParentsUpToTheHospitalColumn(): void
    {
        $tables = [
            $note = PluginDataTable::onParent('acme_note', 'acme_item', 'item_id'),
            PluginDataTable::onParent('acme_item', 'acme_case', 'case_id'),
            PluginDataTable::withHospital('acme_case'),
        ];

        self::assertSame(
            'FROM "acme_note" t0 JOIN "acme_item" t1 ON t1.id = t0."item_id" JOIN "acme_case" t2 ON t2.id = t1."case_id" WHERE t2."hospital_id" = :hospital',
            $this->from($note, $tables),
        );
    }

    public function testACoreParentIsSelectedByItsHospital(): void
    {
        $duplicate = PluginDataTable::onParent('acme_duplicate', 'import', 'import_id');

        self::assertSame(
            'FROM "acme_duplicate" t0 JOIN "import" t1 ON t1.id = t0."import_id" WHERE t1.hospital_id = :hospital',
            $this->from($duplicate, [$duplicate]),
        );
    }

    public function testAParentOutsideTheListSelectsNothing(): void
    {
        $item = PluginDataTable::onParent('acme_item', 'acme_case', 'case_id');

        self::assertNull($this->from($item, [$item]));
    }

    /**
     * @param list<PluginDataTable> $tables
     */
    private function from(PluginDataTable $table, array $tables): ?string
    {
        return RemovedPluginHospitalDataParticipant::from($table, $tables, static fn (string $name): string => '"'.$name.'"');
    }
}
