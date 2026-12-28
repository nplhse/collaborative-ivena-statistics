<?php

declare(strict_types=1);

namespace App\Statistics\UI\Http\Controller;

use App\Statistics\Application\StatisticsQueryKeys;
use App\Statistics\Application\StatisticsQueryValue;
use App\Statistics\Application\TopList\TopListLimitPolicy;
use App\Statistics\Application\TopList\TopListPageSizePolicy;
use Symfony\Component\HttpFoundation\InputBag;

final readonly class TopListsRequestModelFactory
{
    public function __construct(
        private TopListLimitPolicy $topListLimitPolicy,
        private TopListPageSizePolicy $topListPageSizePolicy,
    ) {
    }

    /**
     * @template T of string|int|float|bool|null
     *
     * @param InputBag<T> $query
     */
    public function fromQuery(InputBag $query, string $topListKey = ''): TopListsRequestModel
    {
        return new TopListsRequestModel(
            $topListKey,
            $this->topListLimitPolicy->normalize(StatisticsQueryValue::text($query, StatisticsQueryKeys::LIMIT)),
            StatisticsQueryValue::positiveInt($query, StatisticsQueryKeys::PAGE) ?? 1,
            '1' === StatisticsQueryValue::text($query, StatisticsQueryKeys::COMPARE),
            $this->topListPageSizePolicy->normalize(StatisticsQueryValue::text($query, StatisticsQueryKeys::PER_PAGE)),
        );
    }
}
