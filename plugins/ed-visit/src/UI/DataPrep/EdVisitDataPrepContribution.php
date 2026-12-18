<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\UI\DataPrep;

use App\Encounter\Application\Contract\DepartmentCatalogInterface;
use App\Encounter\Contract\DataPrep\DataPrepCatalog;
use App\Encounter\Contract\DataPrep\DataPrepContributionInterface;
use App\Encounter\Contract\DataPrep\DataPrepLocalMap;
use App\Encounter\Contract\DataPrep\DataPrepReview;
use Cois\Plugin\EdVisit\Application\Catalog\MtsCatalog;
use Cois\Plugin\EdVisit\Application\Dimension\EdVisitDimension;
use Cois\Plugin\EdVisit\Domain\Enum\CareLevel;
use Cois\Plugin\EdVisit\Domain\Enum\Disposition;
use Cois\Plugin\EdVisit\UI\Http\Controller\DataPrep\ShowLocalMapController;
use Cois\Plugin\EdVisit\UI\Http\Controller\Review\ListReviewHospitalsController;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The `ed_visit` part of the data preparation tool (#1301): schema file, the ORBIS MTS profile, the schema module
 * (vitals, dispositions, care levels, departments, MTS catalog format), the bundled MTS catalog with its public
 * endpoint, the department names the import resolves (bundled at download only, #1638) and the local map of departments,
 * stations and dispositions.
 *
 * The files live in the plugin's `data-prep/` folder (step 4h of #1300); their paths are built from the bundle
 * directory, so they resolve wherever the package is installed.
 *
 * @psalm-suppress UnusedClass Tagged via DataPrepContributionInterface.
 */
final readonly class EdVisitDataPrepContribution implements DataPrepContributionInterface
{
    private const string ASSETS = '/data-prep';

    /** Catalog id of the department names; the `departments` section of the local map refers to it (ed-visit.js). */
    public const string DEPARTMENT_NAMES = 'department-names';

    /** @psalm-suppress PossiblyUnusedMethod Autowired. */
    public function __construct(
        private MtsCatalog $mtsCatalog,
        private DepartmentCatalogInterface $departmentCatalog,
    ) {
    }

    #[\Override]
    public function schema(): string
    {
        return EdVisitDimension::SCHEMA;
    }

    #[\Override]
    public function schemaFile(): string
    {
        return $this->asset('/schema/ed_visit.v1.json');
    }

    #[\Override]
    public function profileFiles(): array
    {
        return [$this->asset('/profiles/orbis-mts.json')];
    }

    #[\Override]
    public function scriptFile(): string
    {
        return $this->asset('/js/ed-visit.js');
    }

    #[\Override]
    public function catalogs(): array
    {
        return [
            new DataPrepCatalog(MtsCatalog::ID, $this->mtsCatalog->bundledToolCatalog(), 'app_encounter_data_prep_mts_catalog'),
            // The department catalog is private reference data (ADR 020): bundled when a beta user downloads the tool,
            // without a public endpoint. The import stays authoritative if the catalog changes later (#1638).
            new DataPrepCatalog(self::DEPARTMENT_NAMES, [
                'format' => 'encounter-name-list',
                'version' => 1,
                'id' => self::DEPARTMENT_NAMES,
                'names' => $this->departmentCatalog->uniqueNames(),
            ]),
        ];
    }

    #[\Override]
    public function localMap(): DataPrepLocalMap
    {
        return new DataPrepLocalMap(
            $this->asset('/local-map/template.json'),
            $this->asset('/local-map/example.json'),
            ShowLocalMapController::ROUTE,
        );
    }

    /**
     * The match review, linked from the guide next to the upload (#2464); its title in the `encounter` domain until the
     * plugin has its own.
     */
    #[\Override]
    public function review(): DataPrepReview
    {
        return new DataPrepReview(ListReviewHospitalsController::ROUTE, new TranslatableMessage('encounter.review.title', [], 'encounter'));
    }

    /**
     * Texts of ed-visit.js (#2743); in the `encounter` domain until the plugin has its own (#2464).
     */
    #[\Override]
    public function messages(): array
    {
        $js = 'encounter.data_prep.js.';
        $message = static fn (string $key): TranslatableMessage => new TranslatableMessage($key, [], 'encounter');

        $messages = array_map(static fn (string $key): TranslatableMessage => $message($js.$key), [
            'skipped_noAge' => 'skipped_no_age',
            'skipped_noSex' => 'skipped_no_sex',
            'reportAgeFromBirthDate' => 'report_age_from_birth_date',
            'reportAgeClamped' => 'report_age_clamped',
            'reportCareLevelUnknown' => 'report_care_level_unknown',
            'reportVitalsEmptied' => 'report_vitals_emptied',
            'catalogCounts' => 'catalog_counts',
            'mapSection_departments' => 'map_departments',
            'mapSection_stations' => 'map_stations',
            'mapSection_dispositions' => 'map_dispositions',
            'mapEditHint' => 'map_edit_hint',
            'mapEditCareLevel' => 'map_edit_care_level',
            'mapEditCareLevelNone' => 'map_edit_care_level_none',
        ]);
        $messages['mapWhy'] = $message('encounter.data_prep.tool.map_why');
        foreach (CareLevel::cases() as $level) {
            $messages['mapValue_stations_'.$level->value] = $message('encounter.care_level.'.$level->value);
        }
        foreach (Disposition::cases() as $disposition) {
            $messages['mapValue_dispositions_'.$disposition->value] = $message('encounter.disposition.'.$disposition->value);
        }

        return $messages;
    }

    private function asset(string $path): string
    {
        return \dirname(__DIR__, 3).self::ASSETS.$path;
    }
}
