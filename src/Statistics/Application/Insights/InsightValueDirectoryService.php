<?php

declare(strict_types=1);

namespace App\Statistics\Application\Insights;

use App\Allocation\Application\Explore\ExploreShowUrlResolver;
use App\Shared\Application\Locale\ShareFormatter;
use App\Statistics\Application\ComparisonPrivacyGate;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\StatisticsPeriodResolver;
use App\Statistics\Application\StatisticsScopeResolver;
use App\Statistics\Application\TopEntityQuery;
use App\Statistics\Application\TopIndicationGroupsQuery;
use App\Statistics\UI\Http\Navigation\StatisticsNavigationUrlBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\UX\Pagination\PaginatorInterface;

final readonly class InsightValueDirectoryService
{
    private const int COUNT_FETCH_LIMIT = 10_000;

    public function __construct(
        private TopEntityQuery $topEntityQuery,
        private TopIndicationGroupsQuery $topIndicationGroupsQuery,
        private StatisticsNavigationUrlBuilder $navigationUrlBuilder,
        private ExploreShowUrlResolver $exploreShowUrlResolver,
        private PaginatorInterface $paginator,
        private ComparisonPrivacyGate $comparisonPrivacyGate,
        private StatisticsScopeResolver $scopeResolver,
        private ShareFormatter $shareFormatter,
    ) {
    }

    /**
     * The comparison rule (#1857) for a list of one dimension: the cases it counts are those with a value in the
     * dimension's column, after scope, period and the filter drawer (#1041), like a top list.
     */
    public function isWithheld(InsightDimensionProviderInterface $provider, StatisticsContext $context): bool
    {
        return $this->comparisonPrivacyGate->isWithheld(
            $context->user,
            $this->scopeResolver->resolveCriteria($context),
            StatisticsPeriodResolver::resolve($context->filter),
            $context->drawerFilter,
            null,
            $provider->key()->projectionColumn(),
        );
    }

    /**
     * @return list<InsightValueRow>
     */
    public function topValues(
        InsightDimensionProviderInterface $provider,
        StatisticsContext $context,
        Request $request,
        int $limit,
    ): array {
        $page = $this->list($provider, $context, $request, null, 'frequency', 1, $limit, clampPageSize: false);

        return $page->rows;
    }

    public function list(
        InsightDimensionProviderInterface $provider,
        StatisticsContext $context,
        Request $request,
        ?string $search,
        string $sort,
        int $page,
        int $limit,
        bool $clampPageSize = true,
    ): InsightDirectoryPage {
        $limit = $clampPageSize
            ? (\in_array($limit, [25, 50, 100], true) ? $limit : 25)
            : max(1, min($limit, self::COUNT_FETCH_LIMIT));
        $page = max(1, $page);
        $sort = 'alpha' === $sort ? 'alpha' : 'frequency';

        $entities = $provider->listEntities($search);
        $countsById = $this->countsById($provider, $context);
        $totalAllocations = $this->totalAllocations($provider, $context);

        $rows = [];
        foreach ($entities as $entity) {
            $count = $countsById[$entity['id']] ?? 0;
            $shareDisplay = $this->shareFormatter->format(
                $totalAllocations > 0 ? (float) (100 * $count / $totalAllocations) : 0.0,
                $request->getLocale(),
                short: true,
            );

            $rows[] = new InsightValueRow(
                $entity['id'],
                $entity['label'],
                $count,
                $this->navigationUrlBuilder->build(
                    $request,
                    'app_stats_insights_show',
                    [
                        'dimension' => $provider->key()->value,
                        'id' => $entity['id'],
                    ],
                    ['q', 'sort', 'page', 'limit', 'view'],
                ),
                $entity['code'],
                $entity['publicId'],
                $shareDisplay,
                null,
                $entity['contextLabel'],
                $this->exploreShowUrlResolver->resolveUrlForClass(
                    $provider->entityFqcn(),
                    $entity['publicId'],
                ),
            );
        }

        if ('alpha' === $sort) {
            usort(
                $rows,
                static fn (InsightValueRow $a, InsightValueRow $b): int => strcasecmp($a->label, $b->label),
            );
        } else {
            usort(
                $rows,
                static function (InsightValueRow $a, InsightValueRow $b): int {
                    if ($a->count === $b->count) {
                        return strcasecmp($a->label, $b->label);
                    }

                    return $b->count <=> $a->count;
                },
            );
        }

        $numResults = \count($rows);
        $lastPage = max(1, (int) ceil($numResults / $limit));
        $page = min($page, $lastPage);
        $pagination = $this->paginator
            ->query($rows)
            ->perPage($limit)
            ->paginate(page: $page);

        $rankStart = $pagination->getFirstItemNumber() ?? 1;
        $ranked = [];
        foreach ($pagination->getItems() as $index => $row) {
            if (!$row instanceof InsightValueRow) {
                continue;
            }

            $ranked[] = new InsightValueRow(
                $row->id,
                $row->label,
                $row->count,
                $row->url,
                $row->code,
                $row->publicId,
                $row->shareDisplay,
                $rankStart + $index,
                $row->contextLabel,
                $row->exploreUrl,
            );
        }

        return new InsightDirectoryPage($ranked, $totalAllocations, $pagination);
    }

    /**
     * @return array<int, int>
     */
    private function countsById(InsightDimensionProviderInterface $provider, StatisticsContext $context): array
    {
        if (InsightDimensionKey::IndicationGroups === $provider->key()) {
            $data = $this->topIndicationGroupsQuery->fetch($context, self::COUNT_FETCH_LIMIT);
            $counts = [];
            foreach ($data['rows'] as $row) {
                $counts[$row['groupId']] = $row['count'];
            }

            return $counts;
        }

        $data = $this->topEntityQuery->fetch(
            $context,
            self::COUNT_FETCH_LIMIT,
            $provider->key()->projectionJoinProperty(),
            $provider->entityFqcn(),
            requireJoinedEntity: true,
        );

        $counts = [];
        foreach ($data['rows'] as $row) {
            if (null === $row['entityId']) {
                continue;
            }
            $counts[$row['entityId']] = $row['count'];
        }

        return $counts;
    }

    private function totalAllocations(InsightDimensionProviderInterface $provider, StatisticsContext $context): int
    {
        if (InsightDimensionKey::IndicationGroups === $provider->key()) {
            return $this->topIndicationGroupsQuery->fetch($context, 1)['totalAllocations'];
        }

        return $this->topEntityQuery->fetch(
            $context,
            1,
            $provider->key()->projectionJoinProperty(),
            $provider->entityFqcn(),
            requireJoinedEntity: true,
        )['totalAllocations'];
    }
}
