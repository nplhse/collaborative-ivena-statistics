<?php

declare(strict_types=1);

namespace App\Statistics\UI\Http\Controller;

use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\StatisticsQueryKeys;
use Symfony\Component\HttpFoundation\Request;

final class StatisticsPublicScopeRedirector
{
    /**
     * Scope fallbacks (unknown, too small or not allowed) redirect to public silently, without a notice that would
     * reveal which states, dispatch areas or cohorts exist (#1796).
     *
     * @return array{query:array<string,mixed>}|null
     */
    public function maybeRedirectPayload(
        Request $request,
        StatisticsFilter $filter,
    ): ?array {
        if (!$filter->requiresPublicRedirect) {
            return null;
        }

        $query = $request->query->all();
        $query[StatisticsQueryKeys::SCOPE] = StatisticsFilterScope::Public->value;
        foreach (StatisticsQueryKeys::REMOVE_SCOPE_DEPENDENT as $key) {
            unset($query[$key]);
        }

        return ['query' => $query];
    }
}
