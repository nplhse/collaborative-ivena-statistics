<?php

declare(strict_types=1);

namespace App\Statistics\UI\Http\Controller;

use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\Widget\OfferedWidget;
use App\Statistics\Application\Widget\ReleasedResultInterface;
use App\Statistics\Application\Widget\WidgetResultGate;
use App\Statistics\Contract\Widget\StatisticsWidgetProviderInterface;
use App\Statistics\Contract\Widget\WidgetResultInterface;
use App\User\Domain\Entity\User;
use Psr\Log\LoggerInterface;
use Twig\Environment;

/**
 * Turns the widgets of a plugin into cards. An error in one widget is logged and leaves the other cards as they are
 * (ADR 059, "Lifecycle, performance and validation").
 */
final readonly class OverviewWidgetCardFactory
{
    public function __construct(
        private CellSuppressionViewer $cellSuppressionViewer,
        private Environment $twig,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<OfferedWidget> $offeredWidgets
     *
     * @return list<OverviewWidgetCard> without the widgets that have no data
     */
    public function create(StatisticsWidgetProviderInterface $provider, array $offeredWidgets, ?User $user): array
    {
        $ownHospitalIds = $this->cellSuppressionViewer->ownHospitalIds($user);

        $cards = [];
        foreach ($offeredWidgets as $offered) {
            try {
                $card = $this->card($provider, $offered, $ownHospitalIds);
            } catch (\Throwable $exception) {
                $this->logger->error('A statistics widget of a plugin failed.', ['widget' => $offered->widget->key, 'exception' => $exception]);
                $card = OverviewWidgetCard::failed($offered->widget);
            }
            if ($card instanceof OverviewWidgetCard) {
                $cards[] = $card;
            }
        }

        return $cards;
    }

    /**
     * @param list<int>|null $ownHospitalIds
     */
    private function card(StatisticsWidgetProviderInterface $provider, OfferedWidget $offered, ?array $ownHospitalIds): ?OverviewWidgetCard
    {
        $widget = $offered->widget;
        $result = $provider->result($widget->key, $offered->query);
        if (!$result instanceof WidgetResultInterface) {
            return null;
        }

        $released = WidgetResultGate::release($widget, $result, $offered->query, $ownHospitalIds);
        if (!$released instanceof ReleasedResultInterface) {
            return OverviewWidgetCard::withheld($widget);
        }

        return OverviewWidgetCard::released(
            $widget,
            null === $offered->query->hospitalIds ? null : \count($offered->query->hospitalIds),
            $released,
            null === $widget->template ? '' : $this->twig->render($widget->template, ['widget' => $widget, 'result' => $released]),
        );
    }
}
