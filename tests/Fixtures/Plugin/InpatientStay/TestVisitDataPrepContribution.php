<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Encounter\Contract\DataPrep\DataPrepCatalog;
use App\Encounter\Contract\DataPrep\DataPrepContributionInterface;
use App\Encounter\Contract\DataPrep\DataPrepLocalMap;
use App\Encounter\Contract\DataPrep\DataPrepReview;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The data preparation contribution of the test schema `test_visit` (#2731): schema file, profile, script module and
 * two catalogs without a public route, so the core tests of the tool need no ED visit plugin. No local map page:
 * only one contribution may define it.
 */
final readonly class TestVisitDataPrepContribution implements DataPrepContributionInterface
{
    #[\Override]
    public function schema(): string
    {
        return TestVisitDimension::SCHEMA;
    }

    #[\Override]
    public function schemaFile(): string
    {
        return __DIR__.'/data-prep/test_visit.v1.json';
    }

    #[\Override]
    public function profileFiles(): array
    {
        return [__DIR__.'/data-prep/profiles/test-visit-poc.json'];
    }

    #[\Override]
    public function scriptFile(): string
    {
        return __DIR__.'/data-prep/js/test-visit.js';
    }

    #[\Override]
    public function catalogs(): array
    {
        return [
            new DataPrepCatalog('test-visit-codes', [
                'format' => 'test-visit-codes',
                'version' => 1,
                'id' => 'test-visit-codes',
                'complaints' => [['code' => 'chest_pain', 'name' => 'Brustschmerz'], ['code' => 'fall', 'name' => 'Sturz']],
            ]),
            new DataPrepCatalog('test-visit-gender-names', [
                'format' => 'encounter-name-list',
                'version' => 1,
                'id' => 'test-visit-gender-names',
                'names' => ['F', 'M'],
            ]),
        ];
    }

    #[\Override]
    public function localMap(): ?DataPrepLocalMap
    {
        return null;
    }

    #[\Override]
    public function review(): ?DataPrepReview
    {
        return null;
    }

    #[\Override]
    public function messages(): array
    {
        return array_map(static fn (string $key): TranslatableMessage => new TranslatableMessage('inpatient_stay_test.test_visit.data_prep.'.$key, [], 'inpatient_stay_test'), [
            'skipped_noAge' => 'skipped_no_age',
            'skipped_noGender' => 'skipped_no_gender',
            'reportGenderFromLocalMap' => 'report_gender_from_local_map',
            'catalogCodes' => 'catalog_codes',
            'mapSection_genderCodes' => 'map_gender_codes',
        ]);
    }
}
