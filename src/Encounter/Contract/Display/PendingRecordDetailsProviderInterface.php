<?php

declare(strict_types=1);

namespace App\Encounter\Contract\Display;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * What a schema shows of its pending records on the detail page of an assignment conflict (#1402): the values to
 * compare with the candidate encounters and the record's other fields. The record is stored in the schema's own
 * table, so only the schema can read it back. The caller has checked `REVIEW` on the record's hospital before it
 * asks, so a provider checks no access itself. Keep it to one query per call.
 */
#[AutoconfigureTag(self::TAG)]
interface PendingRecordDetailsProviderInterface
{
    public const string TAG = 'encounter.pending_record_details';

    public function supports(string $schema): bool;

    /**
     * @param string $recordId the record id the schema gave the core when it recorded the pending assignment
     *
     * @return PendingRecordDetails|null null when the record is gone
     */
    public function detailsFor(string $schema, string $recordId): ?PendingRecordDetails;
}
