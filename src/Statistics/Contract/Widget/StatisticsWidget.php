<?php

declare(strict_types=1);

namespace App\Statistics\Contract\Widget;

use App\Statistics\Contract\FactSource\FactBucket;
use App\Statistics\Contract\StatisticsPolicy;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * A card of the statistics overview that shows one result of a plugin (ADR 059, #2844). Without a template the core
 * renders a KPI card. With a template the core renders a statistics card, and the template fills its body from the
 * released values.
 */
final readonly class StatisticsWidget
{
    /**
     * @param string                     $key      the statistics key, `<plugin key>.<name>`
     * @param StatisticsPolicy           $policy   a widget from encounter data uses `OwnHospitals`
     * @param list<FactBucket>           $buckets  the buckets of a distribution in display order; empty for other forms
     * @param TranslatableInterface|null $unit     the unit of a figure or statistic, for example "min"
     * @param string|null                $template a Twig template of the plugin; required for a distribution
     */
    public function __construct(
        public string $key,
        public TranslatableInterface $label,
        public WidgetForm $form,
        public StatisticsPolicy $policy,
        public array $buckets = [],
        public ?TranslatableInterface $unit = null,
        public ?string $template = null,
    ) {
    }
}
