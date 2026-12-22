<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Shared\Application\DataTable\DataTablePreferenceDefinitionInterface;
use App\Shared\Application\DataTable\DataTablePreferenceSchema;

final class InpatientStayListColumns implements DataTablePreferenceDefinitionInterface
{
    public const string PREFERENCE_KEY = 'explore.inpatient_stays_test';

    #[\Override]
    public function preferenceSchema(): DataTablePreferenceSchema
    {
        return new DataTablePreferenceSchema(
            self::PREFERENCE_KEY,
            columnOrder: ['admittedAt', 'dischargeDiagnosis'],
            defaultVisibleColumns: ['admittedAt'],
            requiredColumns: ['admittedAt'],
            sortKeys: ['admittedAt'],
            defaultSortBy: 'admittedAt',
        );
    }
}
