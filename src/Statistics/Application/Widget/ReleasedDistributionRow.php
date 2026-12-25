<?php

declare(strict_types=1);

namespace App\Statistics\Application\Widget;

use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use Symfony\Contracts\Translation\TranslatableInterface;

final readonly class ReleasedDistributionRow
{
    /**
     * @param string|null                $key    null for the row that adds up the buckets below the limit
     * @param int|null                   $rank   the place in a ranking; null without a limit, for unranked buckets and
     *                                           for the added up row
     * @param int|null                   $cases  null when hidden
     * @param float|null                 $share  percentage of all cases; null when hidden
     * @param CellSuppressionReason|null $hidden why the numbers are hidden
     */
    public function __construct(
        public ?string $key,
        public TranslatableInterface $label,
        public ?int $rank,
        public ?int $cases,
        public ?float $share,
        public ?CellSuppressionReason $hidden,
    ) {
    }
}
