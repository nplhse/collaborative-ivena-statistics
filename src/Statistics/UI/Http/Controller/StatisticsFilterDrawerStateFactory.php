<?php

declare(strict_types=1);

namespace App\Statistics\UI\Http\Controller;

use App\Statistics\Application\Mapping\StatisticsAgeGroupFilter;
use App\Statistics\Application\StatisticsQueryKeys;
use App\Statistics\Application\StatisticsQueryValue;
use Symfony\Component\HttpFoundation\Request;

final class StatisticsFilterDrawerStateFactory
{
    /**
     * @param list<string> $hiddenKeys drawer keys the page does not offer
     *
     * @return array{
     *   values: array<string, string>,
     *   activeCount: int
     * }
     */
    public function fromRequest(Request $request, array $hiddenKeys = []): array
    {
        $values = [];
        $activeCount = 0;

        foreach (StatisticsQueryKeys::DRAWER_FILTERS as $key) {
            // A key the page does not offer sets no filter, so it is neither shown nor counted (#1041).
            $value = \in_array($key, $hiddenKeys, true) ? '' : trim($request->query->getString($key));
            if ('age_group' === $key && '' !== $value && !StatisticsAgeGroupFilter::isKnown($value)) {
                // Unknown age groups set no restriction, so the drawer shows no filter for them either (#1724).
                $value = '';
            }
            if (\in_array($key, StatisticsQueryKeys::DRAWER_FLAGS, true) && '' !== $value) {
                // Flags show as "1" or "0"; any other value sets no filter (#2822).
                $flag = StatisticsQueryValue::optionalFlag($value);
                $value = null === $flag ? '' : ($flag ? '1' : '0');
            }
            $values[$key] = $value;
            if ('' !== $value) {
                ++$activeCount;
            }
        }

        return [
            'values' => $values,
            'activeCount' => $activeCount,
        ];
    }
}
