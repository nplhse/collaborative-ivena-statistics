<?php

declare(strict_types=1);

namespace App\Shared\Application\PersonalData;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Foreign keys to `user` in the tables of a plugin, for the personal data overview of an account (#1576, ADR 052
 * amendment of #2464). The core lists its own references in `PersonalDataCatalog::REFERENCES`; a plugin lists its
 * own here, so that the application names no table of a plugin.
 *
 * A reference uses a kind of record the catalog already has (`PersonalDataCatalog::TYPES`) whose category the
 * account removal keeps (`PersonalDataTreatment::Kept`): the removal leaves these references as the pseudonymous
 * historical reference. A plugin that stores data the removal must delete or clear also implements
 * `AccountRemovalParticipantInterface`.
 */
#[AutoconfigureTag(self::TAG)]
interface PersonalDataReferenceProviderInterface
{
    public const string TAG = 'app.personal_data_reference_provider';

    /**
     * @return array<string, string> `table.column` of a foreign key to `user` => kind of record
     */
    public function personalDataReferences(): array;
}
