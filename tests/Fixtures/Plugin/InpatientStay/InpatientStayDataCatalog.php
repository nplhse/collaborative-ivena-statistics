<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Allocation\Application\Explore\DataCatalog\DataCatalogContributorInterface;
use App\Allocation\Application\Explore\DataCatalog\DataObjectDefinition;
use App\Allocation\Application\Explore\DataCatalog\VariableDefinition;
use App\Allocation\Application\Explore\DataCatalog\VariableGroupDefinition;
use App\Tests\Fixtures\Plugin\InpatientStay\Entity\InpatientStay;

final readonly class InpatientStayDataCatalog implements DataCatalogContributorInterface
{
    public const string KEY = 'test_inpatient_stay';

    #[\Override]
    public function dataObjects(): array
    {
        return [new DataObjectDefinition(self::KEY, InpatientStay::class, 'inpatient_stay_test', 'tabler:bed', [
            new VariableGroupDefinition('test_stay', [
                new VariableDefinition('test_inpatient_stay.admitted_at', 'admittedAt'),
                new VariableDefinition('test_inpatient_stay.discharge_diagnosis', 'dischargeDiagnosis'),
            ]),
        ], contributedByPlugin: true, grantedAttribute: InpatientStayUiAccess::ROLE)];
    }
}
