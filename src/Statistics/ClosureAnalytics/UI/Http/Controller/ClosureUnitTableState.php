<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\UI\Http\Controller;

use App\Statistics\Application\StatisticsQueryValue;
use Symfony\Component\HttpFoundation\Request;

final readonly class ClosureUnitTableState
{
    public const string PAGE_PARAM = 'unitsPage';
    public const string LIMIT_PARAM = 'unitsLimit';
    public const string SORT_PARAM = 'unitsSort';
    public const string ORDER_PARAM = 'unitsOrder';
    public const string COLUMNS_PARAM = 'unitsColumns';
    public const string COLUMN_ORDER_PARAM = 'unitsColumnOrder';
    public const string DEFAULT_SORT = 'duration';
    public const string DEFAULT_ORDER = 'desc';
    public const int DEFAULT_LIMIT = 25;

    /** @var list<int> */
    public const array PAGE_SIZES = [25, 50, 100];

    /** @var list<string> */
    public const array SORT_KEYS = ['hospital', 'name', 'share', 'eventCount', 'duration'];

    public function __construct(
        public int $page,
        public int $limit,
        public string $sortBy,
        public string $orderBy,
    ) {
    }

    public static function fromRequest(
        Request $request,
        int $defaultLimit = self::DEFAULT_LIMIT,
        ?string $defaultSort = null,
        ?string $defaultOrder = null,
    ): self {
        $query = $request->query;
        $fallbackLimit = \in_array($defaultLimit, self::PAGE_SIZES, true) ? $defaultLimit : self::DEFAULT_LIMIT;
        $fallbackSort = \is_string($defaultSort) && \in_array($defaultSort, self::SORT_KEYS, true)
            ? $defaultSort
            : self::DEFAULT_SORT;
        $fallbackOrder = \is_string($defaultOrder) && \in_array($defaultOrder, ['asc', 'desc'], true)
            ? $defaultOrder
            : self::DEFAULT_ORDER;

        return new self(
            StatisticsQueryValue::positiveInt($query, self::PAGE_PARAM) ?? 1,
            StatisticsQueryValue::intOneOf($query, self::LIMIT_PARAM, self::PAGE_SIZES, $fallbackLimit),
            StatisticsQueryValue::oneOf($query, self::SORT_PARAM, self::SORT_KEYS, $fallbackSort),
            StatisticsQueryValue::sortDirection($query, self::ORDER_PARAM, $fallbackOrder),
        );
    }
}
