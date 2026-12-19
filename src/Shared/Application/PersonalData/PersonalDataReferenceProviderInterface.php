<?php

declare(strict_types=1);

namespace App\Shared\Application\PersonalData;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Foreign keys to `user` in the tables of a plugin, for the personal data overview of an account (#1576, ADR 052
 * amendment of #2464). The core lists its own references in `PersonalDataCatalog::REFERENCES`; a plugin lists its
 * own here, so that the application names no table of a plugin.
 *
 * A reference uses a kind of record the catalog already has (`PersonalDataCatalog::TYPES`). A plugin whose data the
 * account removal must delete or clear also implements `AccountRemovalParticipantInterface`, as the contexts of the
 * application do.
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
