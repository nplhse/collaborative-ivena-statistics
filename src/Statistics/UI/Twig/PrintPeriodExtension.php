<?php

declare(strict_types=1);

namespace App\Statistics\UI\Twig;

use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\StatisticsPeriod;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Attribute\AsTwigFunction;

final readonly class PrintPeriodExtension
{
    public function __construct(
        private ClockInterface $clock,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * First and last day of the last 12 months for a printout, where "last" says nothing later (#1403). The other
     * periods name their dates themselves and give null.
     */
    #[AsTwigFunction(name: 'stats_print_period_dates')]
    public function dates(?string $period): ?string
    {
        if (StatisticsFilterPeriod::Last12Months->value !== $period) {
            return null;
        }

        return $this->translator->trans('stats.print.period_dates', [
            'from' => StatisticsPeriod::overviewPeriodStart(),
            'to' => $this->clock->now(),
        ], 'statistics');
    }
}
