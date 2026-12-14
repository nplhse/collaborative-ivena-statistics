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
    public const array SORT_KEYS = ['name', 'open', 'deferred'];

    public const string DEFAULT_SORT_BY = 'name';

    /**
     * @return list<array<string, mixed>>
     */
    public static function columns(): array
    {
        return [
            [
                'key' => 'name',
                'type' => 'custom',
                'label' => 'label.hospital',
                'cellTemplate' => '@Encounter/assignment/_pool_cell.html.twig',
                'sortable' => true,
                'sortKey' => 'name',
            ],
            self::count('open', 'encounter.assignment.pool.open'),
            self::count('deferred', 'encounter.assignment.pool.deferred'),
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
