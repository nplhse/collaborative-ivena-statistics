<?php

declare(strict_types=1);

namespace App\Shared\Application\HospitalDataRemoval;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Removes what a context stores about one hospital when the hospital's data is removed (#1539, ADR 052 section 9).
 * The hospital row itself stays; it is not touched here.
 *
 * Called by the hospital data removal in a background job, in descending priority (`#[AsTaggedItem(priority: …)]`):
 * imports first (they take their allocations, closures, projection rows and files with them), then the rest of each
 * context, statistics refreshes last. The steps are not one transaction, because a hospital can hold millions of
 * rows; every participant must therefore be safe to run again: a second run finds nothing left and changes nothing.
 *
 * A participant that cannot go on yet (for example because an import of the hospital is still running) throws
 * Symfony's `RecoverableMessageHandlingException`; the job is retried later and the participants that already ran
 * find nothing more to do.
 */
#[AutoconfigureTag(self::TAG)]
interface HospitalDataRemovalParticipantInterface
{
    public const string TAG = 'app.hospital_data_removal_participant';

    /**
     * Short snake_case name of the participant, used as the step name in the removal report.
     */
    public function key(): string;

    /**
     * Name of the step on the removal pages. A plugin uses its own translation domain.
     */
    public function label(): TranslatableInterface;

    /**
     * How many rows the removal will take, per item (snake_case), for the preview.
     *
     * @return array<string, int>
     */
    public function countForHospital(int $hospitalId): array;

    /**
     * Removes the context's data of the hospital.
     *
     * @return array<string, int> number of rows per item (snake_case), for the removal report
     */
    public function removeForHospital(int $hospitalId): array;
}
