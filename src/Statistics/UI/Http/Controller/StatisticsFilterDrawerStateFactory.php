<?php

declare(strict_types=1);

namespace App\Statistics\UI\Http\Controller;

use App\Statistics\Application\StatisticsDrawerFilterFactory;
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
            if (!StatisticsDrawerFilterFactory::acceptsValue($key, $value)) {
                // An invalid value sets no filter, so the drawer shows none either (#1724, #2699).
                $value = '';
            } elseif (\in_array($key, StatisticsQueryKeys::DRAWER_FLAGS, true)) {
                $value = StatisticsQueryValue::optionalFlag($value) ? '1' : '0';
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
