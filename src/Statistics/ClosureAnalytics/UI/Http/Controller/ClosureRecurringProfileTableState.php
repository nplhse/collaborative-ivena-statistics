<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\UI\Http\Controller;

use App\Statistics\Application\StatisticsQueryValue;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureRecurringProfileTableQuery;
use Symfony\Component\HttpFoundation\Request;

final readonly class ClosureRecurringProfileTableState
{
    public const string PAGE_PARAM = 'profilesPage';
    public const string LIMIT_PARAM = 'profilesLimit';
    public const string SORT_PARAM = 'profilesSort';
    public const string ORDER_PARAM = 'profilesOrder';
    public const string SEARCH_PARAM = 'profileQ';
    public const string DEFAULT_SORT = 'eventCount';
    public const string DEFAULT_ORDER = 'desc';
    public const int DEFAULT_LIMIT = 25;

    /** @var list<int> */
    public const array PAGE_SIZES = [25, 50, 100];

    public function __construct(
        public int $page,
        public int $limit,
        public string $sortBy,
        public string $orderBy,
        public string $profileQ,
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
        $fallbackSort = \is_string($defaultSort) && \in_array($defaultSort, ClosureRecurringProfileTableQuery::SORT_KEYS, true)
            ? $defaultSort
            : self::DEFAULT_SORT;
        $fallbackOrder = \is_string($defaultOrder) && \in_array($defaultOrder, ['asc', 'desc'], true)
            ? $defaultOrder
            : self::DEFAULT_ORDER;

        return new self(
            StatisticsQueryValue::positiveInt($query, self::PAGE_PARAM) ?? 1,
            StatisticsQueryValue::intOneOf($query, self::LIMIT_PARAM, self::PAGE_SIZES, $fallbackLimit),
            StatisticsQueryValue::oneOf($query, self::SORT_PARAM, ClosureRecurringProfileTableQuery::SORT_KEYS, $fallbackSort),
            StatisticsQueryValue::sortDirection($query, self::ORDER_PARAM, $fallbackOrder),
            mb_strcut(StatisticsQueryValue::text($query, self::SEARCH_PARAM), 0, 200),
        );
    }

    public function toTableQuery(): ClosureRecurringProfileTableQuery
    {
        return new ClosureRecurringProfileTableQuery(
            $this->sortBy,
            $this->orderBy,
            $this->profileQ,
        );
    }
}
