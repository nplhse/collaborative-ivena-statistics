<?php

declare(strict_types=1);

namespace App\Statistics\Application\Widget;

use App\Statistics\Application\Contract\PluginAggregateAccessInterface;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\OwnHospitalsScope;
use App\Statistics\Application\StatisticsPeriodResolver;
use App\Statistics\Application\StatisticsScopeResolver;
use App\Statistics\Contract\StatisticsPolicy;
use App\Statistics\Contract\Widget\StatisticsWidgetProviderInterface;
use App\Statistics\Contract\Widget\WidgetQuery;
use App\User\Domain\Entity\User;

/**
 * The one check point for the widgets of the statistics overview (ADR 059, "Visibility and permissions"): the page asks
 * it before it embeds a frame, and the frame asks it again. The scope is never reduced to the hospitals that would be
 * allowed.
 */
final readonly class OfferedWidgets
{
    public function __construct(
        private OwnHospitalsScope $ownHospitalsScope,
        private PluginAggregateAccessInterface $aggregateAccess,
        private StatisticsScopeResolver $scopeResolver,
    ) {
    }

    /**
     * @return list<OfferedWidget> in the order of the provider
     */
    public function of(StatisticsWidgetProviderInterface $provider, StatisticsContext $context): array
    {
        $user = $context->user;
        if (!$user instanceof User) {
            return [];
        }

        $queries = [];
        $offered = [];
        foreach ($provider::widgets() as $widget) {
            $policy = $widget->policy->value;
            if (!\array_key_exists($policy, $queries)) {
                $queries[$policy] = match ($widget->policy) {
                    StatisticsPolicy::OwnHospitals => $this->ownHospitalsQuery($user, $context, $provider::pluginKey()),
                    StatisticsPolicy::Shared => $this->sharedQuery($context),
                };
            }
            if ($queries[$policy] instanceof WidgetQuery) {
                $offered[] = new OfferedWidget($widget, $queries[$policy]);
            }
        }

        return $offered;
    }

    private function ownHospitalsQuery(User $user, StatisticsContext $context, string $pluginKey): ?WidgetQuery
    {
        $hospitalIds = $this->ownHospitalsScope->hospitalIds($user, $context->filter);

        return $this->aggregateAccess->canViewAggregates($user, $pluginKey, $hospitalIds)
            ? $this->query($context, $hospitalIds, null)
            : null;
    }

    private function sharedQuery(StatisticsContext $context): ?WidgetQuery
    {
        $criteria = $this->scopeResolver->resolveCriteria($context);
        // The resolver also returns null for a state or cohort without hospitals; only these two scopes have no list.
        $hasNoHospitalList = StatisticsFilterScope::Public === $context->filter->scope || null !== $criteria->dispatchAreaId;
        if ([] === $criteria->hospitalIds || (null === $criteria->hospitalIds && !$hasNoHospitalList)) {
            return null;
        }

        return $this->query($context, $criteria->hospitalIds, $criteria->dispatchAreaId);
    }

    /**
     * @param list<int>|null $hospitalIds
     */
    private function query(StatisticsContext $context, ?array $hospitalIds, ?int $dispatchAreaId): WidgetQuery
    {
        $period = StatisticsPeriodResolver::resolve($context->filter);

        return new WidgetQuery($hospitalIds, $dispatchAreaId, $period->from, $period->toExclusive);
    }
}
