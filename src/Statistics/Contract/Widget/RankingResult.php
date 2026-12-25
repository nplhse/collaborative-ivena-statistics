<?php

declare(strict_types=1);

namespace App\Statistics\Contract\Widget;

use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Cases per value of a list that is known only at runtime, for example a catalog in the database. The values and the
 * declared buckets of the widget together form one partition. The core ranks the values and computes the shares.
 */
final readonly class RankingResult implements WidgetResultInterface
{
    /**
     * PHP turns a numeric key into an integer; the core uses it as text.
     *
     * @param array<array-key, array{cases: int, hospitalIds: list<int>}> $buckets            key of a value or of a declared
     *                                                                                        bucket => cases and the hospitals
     *                                                                                        that contributed
     * @param array<array-key, TranslatableInterface>                     $labels             key of a value => its name; the
     *                                                                                        declared buckets have their label
     *                                                                                        in the widget
     * @param array<int, int>                                             $casesByHospital    hospital id => cases of the whole result
     * @param array<int, int>|null                                        $allCasesByHospital as in {@see DistributionResult}
     */
    public function __construct(
        public array $buckets,
        public array $labels,
        public array $casesByHospital,
        public ?array $allCasesByHospital = null,
    ) {
    }
}
