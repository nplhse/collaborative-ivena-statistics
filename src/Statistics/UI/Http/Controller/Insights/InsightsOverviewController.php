<?php

declare(strict_types=1);

namespace App\Statistics\UI\Http\Controller\Insights;

use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\Insights\InsightDimensionKey;
use App\Statistics\Application\Insights\InsightDimensionProviderInterface;
use App\Statistics\Application\Insights\InsightDimensionRegistry;
use App\Statistics\Application\Insights\InsightValueDirectoryService;
use App\Statistics\Application\Insights\InsightValueRow;
use App\Statistics\Application\StatisticsContextFactory;
use App\Statistics\Application\StatisticsDrawerFilterFactory;
use App\Statistics\UI\Http\Controller\StatisticsFilterValueResolver;
use App\Statistics\UI\Http\Controller\StatisticsPublicScopeRedirector;
use App\Statistics\UI\Http\Navigation\ComparisonWidenUrlBuilder;
use App\Statistics\UI\Http\Navigation\StatisticsNavigationUrlBuilder;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Translation\TranslatableMessage;

final class InsightsOverviewController extends AbstractController
{
    private const int FEATURED_TOP_LIMIT = 25;

    private const int TEASER_TOP_LIMIT = 5;

    public function __construct(
        private readonly StatisticsContextFactory $statisticsContextFactory,
        private readonly StatisticsPublicScopeRedirector $publicScopeRedirector,
        private readonly InsightsPageChromeFactory $chromeFactory,
        private readonly InsightDimensionRegistry $registry,
        private readonly InsightValueDirectoryService $directoryService,
        private readonly StatisticsNavigationUrlBuilder $navigationUrlBuilder,
        private readonly StatisticsDrawerFilterFactory $drawerFilterFactory,
        private readonly ComparisonWidenUrlBuilder $comparisonWidenUrlBuilder,
    ) {
    }

    #[Route('/statistics/insights', name: 'app_stats_insights', methods: ['GET'])]
    public function __invoke(
        Request $request,
        #[CurrentUser] ?User $user,
        #[ValueResolver(StatisticsFilterValueResolver::class)] StatisticsFilter $filter,
    ): Response {
        $publicRedirect = $this->publicScopeRedirector->maybeRedirectPayload($request, $filter);
        if (null !== $publicRedirect) {
            if (null !== $publicRedirect['notice']) {
                $this->addFlash('error', new TranslatableMessage($publicRedirect['notice']->value, domain: 'statistics'));
            }

            return $this->redirectToRoute('app_stats_insights', $publicRedirect['query']);
        }

        // #1041: every list counts the cases the drawer keeps. Several dimensions share the page, so no field is hidden.
        $context = $this->statisticsContextFactory->create($user, $filter, drawerFilter: $this->drawerFilterFactory->fromRequest($request));
        $featured = $this->registry->featured();
        $groupsProvider = $this->registry->get(InsightDimensionKey::IndicationGroups);
        // #1857: each list is checked on its own cases; a withheld list renders a placeholder (rows null).
        $featuredRows = $this->rowsUnlessWithheld($featured, $context, $request, self::FEATURED_TOP_LIMIT);
        $groupRows = $this->rowsUnlessWithheld($groupsProvider, $context, $request, self::FEATURED_TOP_LIMIT);

        $teasers = [];
        foreach ($this->registry->overviewTeasers() as $provider) {
            $teasers[] = [
                'key' => $provider->key()->value,
                'labelKey' => $provider->labelTranslationKey(),
                'icon' => $provider->icon(),
                'url' => $this->navigationUrlBuilder->build(
                    $request,
                    'app_stats_insights_dimension',
                    ['dimension' => $provider->key()->value],
                    ['q', 'sort', 'page', 'limit', 'view'],
                ),
                'rows' => $this->rowsUnlessWithheld($provider, $context, $request, self::TEASER_TOP_LIMIT),
            ];
        }

        $searchUrl = $this->navigationUrlBuilder->build($request, 'app_stats_insights_search');
        $providers = [$featured, $groupsProvider, ...$this->registry->overviewTeasers()];
        $anyWithheld = fn (StatisticsContext $candidate): bool => array_any(
            $providers,
            fn (InsightDimensionProviderInterface $provider): bool => $this->directoryService->isWithheld($provider, $candidate),
        );
        $comparisonWithheld = $anyWithheld($context);

        return $this->render('@Statistics/insights/overview.html.twig', array_merge(
            $this->chromeFactory->templateVars($request, 'app_stats_insights', $user, $filter),
            $this->chromeFactory->drawerVars($request, 'app_stats_insights'),
            [
                'comparisonWithheld' => $comparisonWithheld,
                'comparisonWidenUrl' => $comparisonWithheld
                    ? $this->comparisonWidenUrlBuilder->build($request, 'app_stats_insights', $context, $anyWithheld)
                    : null,
                'featured' => [
                    'key' => $featured->key()->value,
                    'labelKey' => $featured->labelTranslationKey(),
                    'allLinkKey' => $featured->allValuesLinkTranslationKey(),
                    'url' => $this->navigationUrlBuilder->build(
                        $request,
                        'app_stats_insights_dimension',
                        ['dimension' => $featured->key()->value],
                        ['q', 'sort', 'page', 'limit', 'view'],
                    ),
                    'rows' => $featuredRows,
                    'topListUrl' => $this->navigationUrlBuilder->build(
                        $request,
                        'app_stats_top_lists_show',
                        ['report' => 'top_diagnoses'],
                    ),
                    'groups' => [
                        'labelKey' => $groupsProvider->labelTranslationKey(),
                        'allLinkKey' => $groupsProvider->allValuesLinkTranslationKey(),
                        'url' => $this->navigationUrlBuilder->build(
                            $request,
                            'app_stats_insights_dimension',
                            ['dimension' => $featured->key()->value, 'view' => 'groups'],
                            ['q', 'sort', 'page', 'limit'],
                        ),
                        'rows' => $groupRows,
                    ],
                ],
                'teasers' => $teasers,
                'searchUrl' => $searchUrl,
            ],
        ));
    }

    /**
     * @return list<InsightValueRow>|null null when the comparison rule withholds the list
     */
    private function rowsUnlessWithheld(InsightDimensionProviderInterface $provider, StatisticsContext $context, Request $request, int $limit): ?array
    {
        if ($this->directoryService->isWithheld($provider, $context)) {
            return null;
        }

        return $this->directoryService->topValues($provider, $context, $request, $limit);
    }
}
