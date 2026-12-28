<?php

declare(strict_types=1);

namespace App\Statistics\Application\Widget;

use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use Symfony\Contracts\Translation\TranslatableInterface;

final readonly class ReleasedStatisticGroup
{
    /**
     * @param ReleasedStatistic|null     $statistic null when hidden
     * @param CellSuppressionReason|null $hidden    why the statistic is hidden
     */
    public function __construct(
        public string $key,
        public TranslatableInterface $label,
        public ?ReleasedStatistic $statistic,
        public ?CellSuppressionReason $hidden,
    ) {
    }
}
