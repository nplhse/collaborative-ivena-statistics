<?php

declare(strict_types=1);

namespace App\Encounter\UI\Twig;

/**
 * Columns of the data pool table on the entry page of the assignment conflicts (#1402): one row per hospital
 * the user may review. The sort keys are the single source for the controller.
 */
final class AssignmentPoolColumns
{
    /** @var list<string> */
    public const array SORT_KEYS = ['name', 'open', 'deferred', 'newest_open'];

    public const string DEFAULT_SORT_BY = 'name';

    /**
     * @return list<array<string, mixed>>
     */
    public static function columns(): array
    {
        return [
            [
                'key' => 'name',
                'type' => 'link',
                'label' => 'label.hospital',
                'property' => 'name',
                'sortable' => true,
                'sortKey' => 'name',
                'route' => 'app_tools_encounter_assignments_hospital',
                'routeParams' => ['id' => 'id'],
            ],
            self::count('open', 'encounter.assignment.pool.open'),
            self::count('deferred', 'encounter.assignment.pool.deferred'),
            [
                'key' => 'newest_open',
                'type' => 'datetime',
                'label' => 'encounter.assignment.pool.newest_open',
                'labelDomain' => 'encounter',
                'property' => 'newest_open',
                'format' => 'd.m.Y',
                'emptyValue' => '–',
                'nowrap' => true,
                'sortable' => true,
                'sortKey' => 'newest_open',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function count(string $key, string $label): array
    {
        return [
            'key' => $key,
            'type' => 'number',
            'label' => $label,
            'labelDomain' => 'encounter',
            'property' => $key,
            'align' => 'end',
            'format' => ['decimals' => 0],
            'sortable' => true,
            'sortKey' => $key,
        ];
    }
}
