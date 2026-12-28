<?php

declare(strict_types=1);

namespace App\Statistics\UI\Http\Controller;

use App\Statistics\Application\Widget\ReleasedDistribution;
use App\Statistics\Application\Widget\ReleasedFigure;
use App\Statistics\Application\Widget\ReleasedGroupedStatistic;
use App\Statistics\Application\Widget\ReleasedResultInterface;
use App\Statistics\Application\Widget\ReleasedStatistic;
use App\Statistics\Contract\Widget\StatisticsWidget;

/**
 * One plugin widget as the overview shows it: the released values, or the reason why there are none.
 */
final readonly class OverviewWidgetCard
{
    /**
     * @param int|null $scopeHospitals hospitals of the scope; null when the scope has no list of hospitals
     * @param string   $body           the rendered template of the plugin; empty for a KPI card
     */
    private function __construct(
        public StatisticsWidget $widget,
        public ?int $scopeHospitals,
        public ?ReleasedResultInterface $result,
        public string $body,
        public bool $failed,
    ) {
    }

    public static function released(StatisticsWidget $widget, ?int $scopeHospitals, ReleasedResultInterface $result, string $body): self
    {
        return new self($widget, $scopeHospitals, $result, $body, false);
    }

    public static function withheld(StatisticsWidget $widget): self
    {
        return new self($widget, null, null, '', false);
    }

    public static function failed(StatisticsWidget $widget): self
    {
        return new self($widget, null, null, '', true);
    }

    public function isWithheld(): bool
    {
        return !$this->failed && !$this->result instanceof ReleasedResultInterface;
    }

    /**
     * The cases or observations behind the card.
     */
    public function base(): int
    {
        return match (true) {
            $this->result instanceof ReleasedFigure, $this->result instanceof ReleasedDistribution => $this->result->cases,
            $this->result instanceof ReleasedStatistic, $this->result instanceof ReleasedGroupedStatistic => $this->result->observations,
            default => 0,
        };
    }

    public function hasHiddenValues(): bool
    {
        return ($this->result instanceof ReleasedDistribution || $this->result instanceof ReleasedGroupedStatistic) && $this->result->hasHiddenValues();
    }
}
