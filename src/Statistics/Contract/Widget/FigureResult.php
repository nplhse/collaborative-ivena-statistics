<?php

declare(strict_types=1);

namespace App\Statistics\Contract\Widget;

/**
 * One number with the cases it is based on.
 */
final readonly class FigureResult implements WidgetResultInterface
{
    /**
     * @param array<int, int>      $casesByHospital    hospital id => cases behind the value
     * @param array<int, int>|null $allCasesByHospital hospital id => cases of the same population and period in all
     *                                                 assignments (ADR 058); required with the policy `Shared`
     */
    public function __construct(
        public int|float $value,
        public array $casesByHospital,
        public ?array $allCasesByHospital = null,
    ) {
    }
}
