<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Infrastructure\PersonalData;

use App\Shared\Application\PersonalData\PersonalDataReferenceProviderInterface;

/**
 * The decisions of the match review and of the validation sample keep the account that made them (ADR 052): the
 * personal data overview counts them as encounter decisions (#2464).
 *
 * @psalm-suppress UnusedClass Tagged via PersonalDataReferenceProviderInterface.
 */
final readonly class EdVisitPersonalDataReferences implements PersonalDataReferenceProviderInterface
{
    #[\Override]
    public function personalDataReferences(): array
    {
        return [
            'encounter_match.decided_by_id' => 'encounter_decisions',
            'encounter_match_carry_over_item.decided_by_id' => 'encounter_decisions',
            'encounter_match_carry_over_validation_item.decided_by_id' => 'encounter_decisions',
            'encounter_validation_item.decided_by_id' => 'encounter_decisions',
            'encounter_validation_sample.created_by_id' => 'encounter_decisions',
        ];
    }
}
