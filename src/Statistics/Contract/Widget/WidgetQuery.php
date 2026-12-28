<?php

declare(strict_types=1);

namespace App\Statistics\Contract\Widget;

/**
 * Scope and period of the statistics overview for a widget. The other filters of the page are not part of it.
 */
final readonly class WidgetQuery
{
    /**
     * @param list<int>|null          $hospitalIds    the hospitals of the scope; null for no restriction by hospital,
     *                                                never null with the policy `OwnHospitals`
     * @param int|null                $dispatchAreaId restricts the scope to one dispatch area, only with the policy `Shared`
     * @param \DateTimeImmutable|null $from           null for no lower bound
     * @param \DateTimeImmutable|null $toExclusive    null for no upper bound
     */
    public function __construct(
        public ?array $hospitalIds,
        public ?int $dispatchAreaId,
        public ?\DateTimeImmutable $from,
        public ?\DateTimeImmutable $toExclusive,
    ) {
    }
}
