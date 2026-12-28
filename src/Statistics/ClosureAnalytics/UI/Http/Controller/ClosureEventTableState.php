<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\UI\Http\Controller;

use App\Statistics\Application\StatisticsQueryValue;
use Symfony\Component\HttpFoundation\Request;

final readonly class ClosureEventTableState
{
    public const string DEFAULT_SORT = 'startsAt';
    public const string DEFAULT_ORDER = 'desc';
    public const int DEFAULT_LIMIT = 25;
    public const string DEFAULT_VIEW = 'events';

    /** @var list<int> */
    public const array PAGE_SIZES = [25, 50, 100];

    /** @var list<string> */
    public const array EVENT_SORT_KEYS = [
        'startsAt',
        'endsAt',
        'hospital',
        'event',
        'closureCount',
        'summedMinutes',
        'actualMinutes',
    ];

    /** @var list<string> */
    public const array INTERVAL_SORT_KEYS = [
        'startsAt',
        'endsAt',
        'hospital',
        'speciality',
        'department',
        'careLevel',
        'reason',
        'closureUnit',
        'durationMinutes',
    ];

    public function __construct(
        public int $page,
        public int $limit,
        public string $sortBy,
        public string $orderBy,
        public string $view,
    ) {
    }

    public static function fromRequest(Request $request, int $defaultLimit = self::DEFAULT_LIMIT): self
    {
        $query = $request->query;
        $view = StatisticsQueryValue::oneOf($query, 'tableView', ['events', 'intervals'], self::DEFAULT_VIEW);

        return new self(
            StatisticsQueryValue::positiveInt($query, 'page') ?? 1,
            StatisticsQueryValue::intOneOf(
                $query,
                'limit',
                self::PAGE_SIZES,
                \in_array($defaultLimit, self::PAGE_SIZES, true) ? $defaultLimit : self::DEFAULT_LIMIT,
            ),
            StatisticsQueryValue::oneOf(
                $query,
                'sortBy',
                'intervals' === $view ? self::INTERVAL_SORT_KEYS : self::EVENT_SORT_KEYS,
                self::DEFAULT_SORT,
            ),
            StatisticsQueryValue::sortDirection($query, 'orderBy', self::DEFAULT_ORDER),
            $view,
        );
    }
}
