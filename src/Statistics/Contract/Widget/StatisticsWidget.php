<?php

declare(strict_types=1);

namespace App\Statistics\Contract\Widget;

use App\Statistics\Contract\FactSource\FactBucket;
use App\Statistics\Contract\StatisticsPolicy;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * A card of the statistics overview that shows one result of a plugin (ADR 059, #2844). The core
 * renders a figure and a statistic as a KPI card. For the other forms it renders a statistics card, and the template of
 * the plugin fills its body from the released values.
 */
final readonly class StatisticsWidget
{
    /**
     * @param string                     $key      the statistics key, `<plugin key>.<name>`
     * @param StatisticsPolicy           $policy   a widget from encounter data uses `OwnHospitals`
     * @param list<FactBucket>           $buckets  the buckets of a distribution or a grouped statistic in display order; of
     *                                             a ranking only the rows without a rank that follow it, for example "not
     *                                             documented"; empty for other forms
     * @param TranslatableInterface|null $unit     the unit of a figure or statistic, for example "min"
     * @param string|null                $template a Twig template of the plugin; required, except that a figure and a statistic take none
     * @param int|null                   $limit    only for a ranking, and required there: the core sorts the values by cases,
     *                                             keeps this many and adds up the others in one row
     */
    public function __construct(
        public string $key,
        public TranslatableInterface $label,
        public WidgetForm $form,
        public StatisticsPolicy $policy,
        public array $buckets = [],
        public ?TranslatableInterface $unit = null,
        public ?string $template = null,
        public ?int $limit = null,
    ) {
    }
}
