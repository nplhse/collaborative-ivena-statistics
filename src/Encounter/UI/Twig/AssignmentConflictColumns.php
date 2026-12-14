<?php

declare(strict_types=1);

namespace App\Encounter\UI\Twig;

/**
 * Columns of the two tabs of a hospital's assignment conflicts (#1402): open conflicts with their decisions, and the
 * records left unassigned for now. The order of the rows is the newest first; the tables do not sort.
 */
final class AssignmentConflictColumns
{
    private const string CELL = '@Encounter/assignment/_conflict_cell.html.twig';

    /**
     * @return list<array<string, mixed>>
     */
    public static function open(): array
    {
        return [
            self::custom('conflict', 'encounter.assignment.column.record'),
            self::custom('kind', 'encounter.assignment.column.kind'),
            self::custom('import', 'encounter.assignment.column.import'),
            self::custom('candidates', 'encounter.assignment.column.candidates'),
            ['key' => 'open', 'type' => 'custom', 'label' => '', 'align' => 'end', 'cellTemplate' => self::CELL],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function deferred(): array
    {
        return [
            self::custom('record', 'encounter.assignment.column.record'),
            self::custom('kind', 'encounter.assignment.column.kind'),
            self::custom('candidates', 'encounter.assignment.column.candidates'),
            self::custom('decided', 'encounter.assignment.column.decided'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function custom(string $key, string $label): array
    {
        return ['key' => $key, 'type' => 'custom', 'label' => $label, 'labelDomain' => 'encounter', 'cellTemplate' => self::CELL];
    }
}
