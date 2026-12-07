<?php

declare(strict_types=1);

namespace App\Tests\Support\DataTable;

use App\Shared\Application\DataTable\DataTablePreferenceDefinitionInterface;
use App\Shared\Application\DataTable\DataTablePreferenceSchema;

/**
 * A table registered only in the test environment (`config/services/data_table_test.yaml`), so that the tests of the
 * generic table preferences do not depend on the tables of another context (#1946).
 *
 * Columns in their default order: `startsAt` (required), `name`, `event`, `actualMinutes`, `hospital`, and `reasons`
 * (hidden by default). Sortable by `startsAt` (default, descending), `actualMinutes` and `name`; 25 rows per page.
 */
final class TestDataTableColumns implements DataTablePreferenceDefinitionInterface
{
    public const string PREFERENCE_KEY = 'test.data_table';

    #[\Override]
    public function preferenceSchema(): DataTablePreferenceSchema
    {
        return DataTablePreferenceSchema::fromColumns(
            self::PREFERENCE_KEY,
            [
                ['key' => 'startsAt', 'required' => true],
                ['key' => 'name'],
                ['key' => 'event'],
                ['key' => 'actualMinutes'],
                ['key' => 'hospital'],
                ['key' => 'reasons', 'visible' => false],
            ],
            sortKeys: ['startsAt', 'actualMinutes', 'name'],
            defaultSortBy: 'startsAt',
            defaultOrderBy: 'desc',
        );
    }
}
