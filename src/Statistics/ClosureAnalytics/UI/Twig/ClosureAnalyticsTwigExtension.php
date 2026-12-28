<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\UI\Twig;

use App\Statistics\ClosureAnalytics\Application\ClosureDurationLabel;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

final class ClosureAnalyticsTwigExtension extends AbstractExtension
{
    public function __construct(private readonly ClosureDurationLabel $durationLabel)
    {
    }

    /**
     * @return list<TwigFilter>
     */
    #[\Override]
    public function getFilters(): array
    {
        return [
            new TwigFilter('closure_duration', $this->durationLabel->format(...)),
        ];
    }
}
