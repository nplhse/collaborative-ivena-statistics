<?php

declare(strict_types=1);

namespace App\Plugin\Contract;

/**
 * What a plugin may use of the application (ADR 057, ADR 059). The architecture tests check the plugins against
 * these lists; docs/02-architecture/plugin-api.md describes them and changes together with them.
 *
 * An entry that ends with `\` covers every class in that namespace. In the integration surface lists a `*` stands for
 * any part of a template path.
 */
final class PluginApiSurface
{
    /**
     * The plugin API: the hooks a plugin uses to add itself to the application, and the parts it passes through them.
     * Strict Semantic Versioning from plugin API 1.0.0.
     *
     * @var list<string>
     */
    public const array HOOKS = [
        'App\Plugin\Contract\\',
        'App\Encounter\Contract\\',
        'App\Statistics\Contract\\',
        'App\Shared\Application\Navigation\Menu\NavigationProviderInterface',
        'App\Shared\Application\Navigation\Menu\Menu',
        'App\Shared\Application\Navigation\Menu\NavGroup',
        'App\Shared\Application\Navigation\Menu\NavItem',
        'App\Shared\Application\Navigation\Menu\NavBadge',
        'App\Shared\Application\Navigation\Menu\NavBadgeColor',
        'App\Shared\Application\Navigation\Tool\ToolProviderInterface',
        'App\Shared\Application\Navigation\Tool\Tool',
        'App\Shared\Application\Navigation\Tool\ToolCategory',
        'App\Shared\Application\Navigation\Tool\ToolTopic',
        'App\Allocation\Application\Explore\Overview\ExploreEntryProviderInterface',
        'App\Allocation\Application\Explore\Overview\ExploreEntry',
        'App\Allocation\Application\Explore\Overview\ExploreGroup',
        'App\Allocation\Application\Explore\Catalog\CatalogGlossaryEntryProviderInterface',
        'App\Allocation\Application\Explore\Catalog\CatalogGlossaryEntry',
        'App\Allocation\Application\Explore\DataCatalog\DataCatalogContributorInterface',
        'App\Allocation\Application\Explore\DataCatalog\DataObjectDefinition',
        'App\Allocation\Application\Explore\DataCatalog\VariableGroupDefinition',
        'App\Allocation\Application\Explore\DataCatalog\VariableDefinition',
        'App\Allocation\Application\Explore\DataCatalog\GlossaryReference',
        'App\Allocation\Application\Explore\DataCatalog\CodeLabels',
        'App\Allocation\Application\DTO\DataCatalog\ValueRange',
        'App\Allocation\Application\Hospital\MyHospitals\Action\MyHospitalActionProviderInterface',
        'App\Allocation\Application\Hospital\MyHospitals\Action\MyHospitalAction',
        'App\Import\Application\Contracts\ImportDataRemoverInterface',
        'App\Import\Application\Contracts\ImportRerunParticipantInterface',
        'App\Import\Application\Contracts\ImportDetailSectionProviderInterface',
        'App\Import\Application\DTO\ImportDetailSection',
        'App\Shared\Application\DataTable\DataTablePreferenceDefinitionInterface',
        'App\Shared\Application\DataTable\DataTablePreferenceSchema',
        'App\Shared\Application\HospitalDataRemoval\HospitalDataRemovalParticipantInterface',
        'App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface',
        'App\Shared\Application\AccountRemoval\RemovedAccount',
        'App\Shared\Application\Audit\PluginAuditInterface',
        'App\Shared\Infrastructure\Audit\Attribute\\',
    ];

    /**
     * The parts of the application a plugin may use without adding itself: whole layers of the released contexts and
     * single classes where only a part is released. Covered by the application promise from application 1.0.
     *
     * Encounter: only these classes, because keys, assignments and grants change only through the core (ADR 028,
     * ADR 029). User: only the user and its roles; the rest is sign-in and security.
     *
     * @var list<string>
     */
    public const array APPLICATION = [
        'App\Allocation\Domain\\',
        'App\Allocation\Application\\',
        'App\Import\Domain\\',
        'App\Import\Application\\',
        'App\Statistics\Domain\\',
        'App\Statistics\Application\\',
        'App\Statistics\UI\Http\Controller\AnalysisContextScopeMode',
        'App\Statistics\UI\Http\Controller\AnalysisContextViewModelFactory',
        'App\Statistics\UI\Http\Controller\OverviewPeriodViewModelFactory',
        'App\Statistics\UI\Http\Controller\StatisticsFilterValueResolver',
        'App\Shared\Domain\\',
        'App\Shared\Application\\',
        'App\Shared\Infrastructure\\',
        'App\Shared\UI\\',
        'App\Encounter\Domain\Entity\Encounter',
        'App\Encounter\Domain\Entity\EncounterAccessGrant',
        'App\Encounter\Domain\Entity\EncounterImport',
        'App\Encounter\Application\Security\EncounterAttribute',
        'App\Encounter\Application\Security\EncounterGrantSubject',
        'App\Encounter\Domain\Enum\EncounterGrantAction',
        'App\Encounter\Domain\Enum\Gender',
        'App\Encounter\Application\Contract\DepartmentCatalogInterface',
        'App\Encounter\Application\Contract\EncounterAccessGrantRepositoryInterface',
        'App\Encounter\Application\Event\EncountersImported',
        'App\User\Domain\Entity\User',
        'App\User\Domain\Security\UserRole',
    ];

    /**
     * Classes in a listed namespace that are not part of the API. A plugin uses PluginAuditInterface instead (#3265).
     *
     * @var list<string>
     */
    public const array EXCLUDED_CLASSES = [
        'App\Shared\Infrastructure\Audit\AuditContext',
        'App\Shared\Infrastructure\Audit\Entity\AuditEntry',
        'App\Shared\Infrastructure\Audit\PluginAudit',
    ];

    /**
     * The fixture API for a plugin's synthetic data (dev, test and demo only, #1300). Experimental: listed so that a
     * plugin may use it, without a compatibility promise.
     *
     * @var list<string>
     */
    public const array FIXTURES = [
        'App\DataFixtures\Allocation\FixtureHospitals',
        'App\DataFixtures\Allocation\PatternAllocationFixture',
        'App\DataFixtures\FixtureVolumeResolver',
        'App\DataFixtures\Generator\Application\ImportBatchPlanner',
        'App\DataFixtures\Generator\Infrastructure\Random\RandomStreams',
        'App\DataFixtures\Purger\FixturePurgeParticipantInterface',
        'App\DataFixtures\SampleData\Application\Event\SampleDataGenerated',
    ];

    /**
     * What a plugin's tests may use of the application besides the lists above (#2897): test helpers, the Foundry
     * factories of the core and the core classes the plugin's integration tests check. Experimental, like the fixture
     * API: listed so that the plugin's tests may use it, without a compatibility promise. The plugin's tests run in a
     * checkout of the application (ADR 057). The test bundles under `tests/Fixtures/Plugin` are allowed as well.
     *
     * @var list<string>
     */
    public const array TEST_SUPPORT = [
        'App\Allocation\Infrastructure\Factory\\',
        'App\Encounter\Application\Contract\EncounterCleanupInterface',
        'App\Encounter\Application\Contract\EncounterKeyChangeSummaryReaderInterface',
        'App\Encounter\Application\Display\EncounterRecordCountRegistry',
        'App\Encounter\Application\Import\EncounterSchemaHandlerRegistry',
        'App\Encounter\Domain\Entity\EncounterKeyState',
        'App\Encounter\Infrastructure\HospitalDataRemoval\EncounterHospitalDataRemovalParticipant',
        'App\Encounter\UI\DataPrep\DataPrepToolRenderer',
        'App\Encounter\UI\Http\Controller\Assignment\UnassignEncounterController',
        'App\Shared\Infrastructure\Audit\Entity\AuditEntry',
        'App\Tests\Support\DataFixtures\LoadsFixtureGroups',
        'App\Tests\Support\Encounter\\',
        'App\Tests\Support\Foundry\DatabaseKernelTestCase',
        'App\Tests\Support\Statistics\PluginAnalysisSupport',
        'App\Tests\Support\Translation\AssertsNoMissingTranslations',
        'App\User\Domain\Factory\UserFactory',
    ];

    /**
     * Templates of the application a plugin may include, embed or extend.
     *
     * @var list<string>
     */
    public const array TEMPLATES = [
        '@Shared/_layout_*.html.twig',
        '@Shared/_embeds/*',
        '@Shared/_macros/*',
        '@Shared/components/*',
        '@Shared/tools/*',
        '@Statistics/_header_*.html.twig',
        '@Allocation/glossary/_catalog_usages.html.twig',
    ];

    /**
     * Twig components of the Shared context a plugin may not use; all others are part of the API. The page layout already
     * contains the navigation, the footer and the locale switcher (#3269).
     *
     * @var list<string>
     */
    public const array EXCLUDED_COMPONENTS = [
        'AdminObjectId',
        'ChoiceSwitch',
        'LocaleSwitcher',
        'Navigation:Footer',
        'Navigation:Primary',
    ];

    /**
     * Twig functions and filters of the application.
     *
     * @var list<string>
     */
    public const array TWIG_FUNCTIONS = [
        'data_table_view_query',
        'explore_entity_link',
        'format_share',
        'help_breadcrumbs',
        'user_display_name',
    ];

    /**
     * Routes of the application a plugin may link to.
     *
     * @var list<string>
     */
    public const array ROUTES = [
        'app_data_table_preferences_save',
        'app_explore_allocation_show',
        'app_explore_index',
        'app_help_glossary_index',
        'app_stats_dashboard',
        'app_tools_data_prep',
        'app_tools_data_prep_local_map',
        'app_tools_index',
    ];

    /**
     * Container parameters of the application.
     *
     * @var list<string>
     */
    public const array PARAMETERS = [
        'app.version',
        'app.encounter.data_prep.version',
    ];

    /**
     * Every PHP class or namespace a plugin may import, except EXCLUDED_CLASSES.
     *
     * @return list<string>
     */
    public static function phpEntries(): array
    {
        return [...self::HOOKS, ...self::APPLICATION, ...self::FIXTURES];
    }
}
