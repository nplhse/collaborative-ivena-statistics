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
    public const array REVIEW_SORT_KEYS = ['name', 'linked_share', 'open', 'visits_unlinked'];

    /** @var list<string> */
    public const array VALIDATION_SORT_KEYS = ['name', 'samples', 'judged_share', 'open'];

    /**
     * @return list<array<string, mixed>>
     */
    public static function review(): array
    {
        $cell = '@EdVisit/review/_pool_cell.html.twig';

        return [
            ['key' => 'name', 'type' => 'custom', 'label' => 'label.hospital', 'cellTemplate' => $cell, 'sortable' => true, 'sortKey' => 'name'],
            ['key' => 'linked', 'type' => 'custom', 'label' => 'encounter.review.pool.linked', 'labelDomain' => 'encounter', 'cellTemplate' => $cell, 'sortable' => true, 'sortKey' => 'linked_share'],
            ['key' => 'open', 'type' => 'custom', 'label' => 'encounter.review.pool.open', 'labelDomain' => 'encounter', 'cellTemplate' => $cell, 'sortable' => true, 'sortKey' => 'open'],
            self::count('visits_unlinked', 'encounter.review.pool.visits_unlinked'),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function validation(): array
    {
        $cell = '@EdVisit/validation/_pool_cell.html.twig';

        return [
            ['key' => 'name', 'type' => 'custom', 'label' => 'label.hospital', 'cellTemplate' => $cell, 'sortable' => true, 'sortKey' => 'name'],
            self::count('samples', 'encounter.validation.pool.samples'),
            ['key' => 'judged', 'type' => 'custom', 'label' => 'encounter.validation.pool.judged', 'labelDomain' => 'encounter', 'cellTemplate' => $cell, 'sortable' => true, 'sortKey' => 'judged_share'],
            self::count('open', 'encounter.validation.pool.open'),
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
