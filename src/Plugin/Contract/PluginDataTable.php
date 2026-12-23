<?php

declare(strict_types=1);

namespace App\Plugin\Contract;

/**
 * A table of a plugin with hospital or personal data (#2888). The application keeps the list of a plugin's tables, so
 * that it can remove the plugin's data of a hospital and find references to an account also after the plugin's code
 * was removed.
 *
 * A table either has its own hospital column (withHospital()) or hangs on a parent table by a foreign key with
 * `ON DELETE CASCADE` (onParent()). The parent is a table of the same plugin that comes later in the list, or one of
 * the core tables in CORE_PARENTS, which the application removes for a hospital itself. Only derived rows hang on
 * `encounter`; clinical records refer to it with `ON DELETE RESTRICT` (ADR 057).
 */
final readonly class PluginDataTable
{
    /** Core tables a plugin table may hang on: the application removes their rows of a hospital. */
    public const array CORE_PARENTS = ['encounter', 'import'];

    /**
     * @param array<string, string> $personColumns column with a foreign key to `user` => kind of record of the
     *                                             personal data catalog, for example `encounter_decisions`
     * @param string|null           $auditedEntity the class of the plugin's audited entity of this table, so that the
     *                                             application can empty the audit changes of removed rows
     */
    private function __construct(
        public string $table,
        public ?string $hospitalColumn,
        public ?string $parentTable,
        public ?string $parentColumn,
        public array $personColumns,
        public ?string $auditedEntity,
    ) {
    }

    /**
     * @param array<string, string> $personColumns column with a foreign key to `user` => kind of record
     */
    public static function withHospital(string $table, string $hospitalColumn = 'hospital_id', array $personColumns = [], ?string $auditedEntity = null): self
    {
        return new self($table, $hospitalColumn, null, null, $personColumns, $auditedEntity);
    }

    /**
     * @param string                $parentColumn  the column of this table with the foreign key to the parent
     * @param array<string, string> $personColumns column with a foreign key to `user` => kind of record
     */
    public static function onParent(string $table, string $parentTable, string $parentColumn, array $personColumns = [], ?string $auditedEntity = null): self
    {
        return new self($table, null, $parentTable, $parentColumn, $personColumns, $auditedEntity);
    }
}
