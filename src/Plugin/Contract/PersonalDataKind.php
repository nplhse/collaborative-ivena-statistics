<?php

declare(strict_types=1);

namespace App\Plugin\Contract;

/**
 * What a row of a plugin's table says about the account it refers to (PluginDataTable::$personColumns, #3266). The
 * personal data overview counts the rows per kind and plugin. The value is the kind of record in the personal data
 * catalog and is stored with the plugin key.
 */
enum PersonalDataKind: string
{
    /** A decision in the data preparation, for example a confirmed match. It stays when the account is removed. */
    case DataPreparationDecision = 'encounter_decisions';

    /** An entry the person created in the plugin, for example a note. It stays without the name of the person. */
    case PluginEntry = 'plugin_entries';
}
