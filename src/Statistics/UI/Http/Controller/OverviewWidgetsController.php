<?php

declare(strict_types=1);

namespace App\Statistics\UI\Http\Controller;

use App\Statistics\Application\ComparisonPrivacyGate;
use App\Statistics\Application\Contract\PluginDisplayNamesInterface;
use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\StatisticsContextFactory;
use App\Statistics\Application\StatisticsPeriodResolver;
use App\Statistics\Application\StatisticsScopeResolver;
use App\Statistics\Application\Widget\OfferedWidgets;
use App\Statistics\Application\Widget\StatisticsWidgetRegistry;
use App\Statistics\Contract\Widget\StatisticsWidgetProviderInterface;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The widgets of one plugin on the statistics overview (ADR 059, #2844).
 */
final class OverviewWidgetsController extends AbstractController
{
    public function __construct(
        private readonly StatisticsContextFactory $statisticsContextFactory,
        private readonly StatisticsScopeResolver $statisticsScopeResolver,
        private readonly ComparisonPrivacyGate $comparisonPrivacyGate,
        private readonly StatisticsWidgetRegistry $widgetRegistry,
        private readonly OfferedWidgets $offeredWidgets,
        private readonly OverviewWidgetCardFactory $cardFactory,
        private readonly PluginDisplayNamesInterface $pluginDisplayNames,
    ) {
    }

    #[Route('/statistics/overview/widgets/{pluginKey}', name: 'app_stats_overview_widgets', methods: ['GET'])]
    public function frame(
        string $pluginKey,
        #[CurrentUser] ?User $user,
        #[ValueResolver(StatisticsFilterValueResolver::class)] StatisticsFilter $filter,
        #[ValueResolver(StatisticsDrawerFilterValueResolver::class)] StatisticsDrawerFilter $drawerFilter,
    ): Response {
        $provider = $this->widgetRegistry->forPlugin($pluginKey);
        if (!$provider instanceof StatisticsWidgetProviderInterface) {
            throw $this->createNotFoundException(\sprintf('No plugin "%s" with statistics widgets is installed.', $pluginKey));
        }

        $context = $this->statisticsContextFactory->create($user, $filter, drawerFilter: $drawerFilter);
        $offeredWidgets = $this->offeredWidgets->of($provider, $context);
        if ([] === $offeredWidgets) {
            throw $this->createAccessDeniedException(\sprintf('The scope does not allow the statistics widgets of the plugin "%s".', $pluginKey));
        }

        $frameId = 'stats-overview-widgets-'.$pluginKey;
        // The widgets do not know the filter drawer, so the overview leaves them out while it is active.
        if ($drawerFilter->isActive() || $this->comparisonPrivacyGate->isWithheld($user, $this->statisticsScopeResolver->resolveCriteria($context), StatisticsPeriodResolver::resolve($filter), $context->drawerFilter)) {
            return $this->render('@Statistics/dashboard/_overview_frame_withheld.html.twig', ['frameId' => $frameId]);
        }

        return $this->render('@Statistics/dashboard/_overview_widgets_frame.html.twig', [
            'frameId' => $frameId,
            'title' => $this->pluginDisplayNames->displayName($pluginKey),
            'cards' => $this->cardFactory->create($provider, $offeredWidgets, $user),
        ]);
    }
}
