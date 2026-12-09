<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\UI\Review;

/**
 * Columns of the data pool tables on the entry page of the match review and of the validation (#1402): one row
 * per hospital the user may review. The sort keys are the single source for the controller.
 */
final class ReviewPoolColumns
{
    public const string DEFAULT_SORT_BY = 'name';

    /** @var list<string> */
    public const array REVIEW_SORT_KEYS = ['name', 'period_from', 'allocations', 'automatic', 'confirmed', 'proposed', 'conflicts', 'no_proposal', 'visits_unlinked'];

    /** @var list<string> */
    public const array VALIDATION_SORT_KEYS = ['name', 'samples', 'items', 'judged', 'open', 'latest_sample'];

    /**
     * @return list<array<string, mixed>>
     */
    public static function review(): array
    {
        return [
            self::hospital('app_tools_encounter_review_hospital'),
            [
                'key' => 'period_from',
                'type' => 'custom',
                'label' => 'encounter.review.pool.period',
                'labelDomain' => 'encounter',
                'cellTemplate' => '@EdVisit/review/_pool_cell.html.twig',
                'sortable' => true,
                'sortKey' => 'period_from',
            ],
            self::count('allocations', 'encounter.review.pool.allocations'),
            self::count('automatic', 'encounter.review.pool.automatic'),
            self::count('confirmed', 'encounter.review.pool.confirmed'),
            self::count('proposed', 'encounter.review.pool.proposed'),
            self::count('conflicts', 'encounter.review.pool.conflicts'),
            self::count('no_proposal', 'encounter.review.pool.no_proposal'),
            self::count('visits_unlinked', 'encounter.review.pool.visits_unlinked'),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function validation(): array
    {
        return [
            self::hospital('app_tools_encounter_validation'),
            self::count('samples', 'encounter.validation.pool.samples'),
            self::count('items', 'encounter.validation.pool.items'),
            self::count('judged', 'encounter.validation.pool.judged'),
            self::count('open', 'encounter.validation.pool.open'),
            [
                'key' => 'latest_sample',
                'type' => 'datetime',
                'label' => 'encounter.validation.pool.latest_sample',
                'labelDomain' => 'encounter',
                'property' => 'latest_sample',
                'format' => 'd.m.Y',
                'emptyValue' => '–',
                'nowrap' => true,
                'sortable' => true,
                'sortKey' => 'latest_sample',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function hospital(string $route): array
    {
        return [
            'key' => 'name',
            'type' => 'link',
            'label' => 'label.hospital',
            'property' => 'name',
            'sortable' => true,
            'sortKey' => 'name',
            'route' => $route,
            'routeParams' => ['id' => 'id'],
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
