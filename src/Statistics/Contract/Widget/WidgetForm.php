<?php

declare(strict_types=1);

namespace App\Statistics\Contract\Widget;

/**
 * What a widget shows (ADR 059, "Privacy"): exactly one result. A plugin with two statistics declares two widgets.
 */
enum WidgetForm: string
{
    /** One number, see {@see FigureResult}. */
    case Figure = 'figure';

    /** Cases per bucket of one partition, see {@see DistributionResult}. */
    case Distribution = 'distribution';

    /** The most frequent values of a list that is known only at runtime, see {@see RankingResult}. */
    case Ranking = 'ranking';

    /** A median with quartiles, see {@see StatisticResult}. The label names the median. Durations use the mean as a Figure. */
    case Statistic = 'statistic';

    /** One statistic per bucket, see {@see GroupedStatisticResult}. */
    case GroupedStatistic = 'grouped_statistic';
}
