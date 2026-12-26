<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Unit\Infrastructure\Obligation;

use App\Plugin\Contract\PersonalDataKind;
use App\Plugin\Contract\PluginDataTable;
use App\Plugin\Infrastructure\Obligation\PluginDataTableCheck;
use PHPUnit\Framework\TestCase;

final class PluginDataTableCheckTest extends TestCase
{
    private const array COLUMNS = [
        'acme_case' => ['id', 'hospital_id', 'created_by_id'],
        'acme_item' => ['id', 'case_id', 'decided_by_id'],
        'acme_note' => ['id', 'import_id'],
        'acme_lookup' => ['id', 'code'],
        'acme_keyless' => ['code', 'hospital_id'],
        'acme_keyless_item' => ['id', 'keyless_code'],
    ];

    private const array FOREIGN_KEYS = [
        ['table_name' => 'acme_case', 'column_name' => 'hospital_id', 'referenced_table' => 'hospital', 'on_delete' => 'c'],
        ['table_name' => 'acme_case', 'column_name' => 'created_by_id', 'referenced_table' => 'user', 'on_delete' => 'n'],
        ['table_name' => 'acme_item', 'column_name' => 'case_id', 'referenced_table' => 'acme_case', 'on_delete' => 'c'],
        ['table_name' => 'acme_item', 'column_name' => 'decided_by_id', 'referenced_table' => 'user', 'on_delete' => 'n'],
        ['table_name' => 'acme_note', 'column_name' => 'import_id', 'referenced_table' => 'import', 'on_delete' => 'c'],
        ['table_name' => 'acme_keyless', 'column_name' => 'hospital_id', 'referenced_table' => 'hospital', 'on_delete' => 'c'],
        ['table_name' => 'acme_keyless_item', 'column_name' => 'keyless_code', 'referenced_table' => 'acme_keyless', 'on_delete' => 'c'],
    ];

    private const array MAPPED = ['acme' => [
        'Acme\Entity\AcmeCase' => 'acme_case',
        'Acme\Entity\AcmeItem' => 'acme_item',
        'Acme\Entity\AcmeNote' => 'acme_note',
        'Acme\Entity\AcmeLookup' => 'acme_lookup',
    ]];

    public function testAListThatMatchesTheDatabaseIsNoProblem(): void
    {
        // acme_lookup refers to no hospital, account, import or encounter and needs no entry.
        self::assertSame([], $this->check([
            PluginDataTable::onParent('acme_item', 'acme_case', 'case_id', ['decided_by_id' => PersonalDataKind::DataPreparationDecision], 'Acme\Entity\AcmeItem'),
            PluginDataTable::withHospital('acme_case', personColumns: ['created_by_id' => PersonalDataKind::DataPreparationDecision]),
            PluginDataTable::onParent('acme_note', 'import', 'import_id'),
        ]));
    }

    public function testEveryMismatchIsAProblem(): void
    {
        self::assertSame([
            'The plugin acme lists the table acme_gone, which does not exist.',
            'The plugin acme lists acme_case.created_by_id as hospital column, but it has no foreign key to hospital.',
            'The plugin acme lists acme_item on acme_case, which is neither a core parent nor listed after it.',
            'The plugin acme lists acme_item.case_id as person column, but it has no foreign key to user.',
            'The plugin acme lists Acme\Entity\AcmeCase as the audited entity of acme_item, which is no entity of the plugin mapped to that table.',
            'The plugin acme lists acme_note on encounter, but acme_note.import_id has no foreign key with ON DELETE CASCADE to it.',
        ], $this->check([
            PluginDataTable::withHospital('acme_gone'),
            PluginDataTable::withHospital('acme_case', 'created_by_id'),
            PluginDataTable::onParent('acme_item', 'acme_case', 'case_id', ['case_id' => PersonalDataKind::DataPreparationDecision], 'Acme\Entity\AcmeCase'),
            PluginDataTable::onParent('acme_note', 'encounter', 'import_id'),
        ]));
    }

    public function testAParentWithoutIdColumnIsAProblem(): void
    {
        self::assertSame(
            ['The plugin acme lists acme_keyless_item on acme_keyless, which has no column id to join it by.'],
            PluginDataTableCheck::check(['acme' => [
                PluginDataTable::onParent('acme_keyless_item', 'acme_keyless', 'keyless_code'),
                PluginDataTable::withHospital('acme_keyless'),
            ]], self::COLUMNS, self::FOREIGN_KEYS, []),
        );
    }

    public function testAnUnlistedTableWithHospitalOrPersonalDataIsAProblem(): void
    {
        self::assertSame([
            'The table acme_item of the plugin acme refers to user, but the plugin\'s dataTables() does not list it.',
            'The table acme_note of the plugin acme refers to import, but the plugin\'s dataTables() does not list it.',
        ], $this->check([PluginDataTable::withHospital('acme_case', personColumns: ['created_by_id' => PersonalDataKind::DataPreparationDecision])]));
    }

    /**
     * @param list<PluginDataTable> $tables
     *
     * @return list<string>
     */
    private function check(array $tables): array
    {
        return PluginDataTableCheck::check(['acme' => $tables], self::COLUMNS, self::FOREIGN_KEYS, self::MAPPED);
    }
}
