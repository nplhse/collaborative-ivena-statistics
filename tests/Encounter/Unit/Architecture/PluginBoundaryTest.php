<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Architecture;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Encounter schema plugins use only the plugin API of the application (ADR 037, extension-points.md), and the
 * application knows no plugin (test bundles and `plugins/`). Deptrac reports the same rule (layer Encounter_Plugin)
 * but does not fail CI, this test does.
 */
final class PluginBoundaryTest extends TestCase
{
    /** A `use` statement that imports an application class; group 1 is the class name. */
    private const string APP_IMPORT = '/^use (App\\\\[^;\s]+)/m';

    /** SQL that reads or writes a table of the ED visit plugin. */
    private const string PLUGIN_TABLE_SQL = '/\b(?:FROM|JOIN|INTO|UPDATE)\s+(?:ed_visit|encounter_match|encounter_suspected_duplicate)\b/i';

    /** A parameter of the ED visit plugin (`ed_visit.*`, its configuration). */
    private const string PLUGIN_PARAMETER = '\\bed_visit\\.[a-z_]';

    /** A reference to a class of the ED visit plugin or its tests. */
    private const string PLUGIN_NAMESPACE = '/Cois\\\\Plugin\\\\EdVisit\\\\/';

    /** Core tests that may name the ED visit plugin (#2714); a directory ends with a slash. */
    private const array CORE_TESTS_NAMING_THE_PLUGIN = [
        '/tests/Encounter/Functional/WithoutEdVisit/',
        '/tests/Support/Kernel/KernelWithoutEdVisit.php',
        '/tests/Support/Kernel/KernelWithoutEncounterSchemas.php',
        '/tests/Encounter/Unit/Architecture/PluginBoundaryTest.php',
        '/tests/Shared/Integration/Infrastructure/Doctrine/CoreMigrationsPathComesFirstTest.php',
    ];

    /** The directory of the ED visit plugin, as a path in a file of the core tests would name it. */
    private const string PLUGIN_PATH = 'plugins/ed-visit';

    /** Directories of the application that must not name a route, table or class of the ED visit plugin (#2464). */
    private const array APPLICATION = ['/src', '/config'];

    /** File types in those directories; translations follow with the plugin's own domain (#2464, A5). */
    private const array APPLICATION_FILE_TYPES = ['php', 'yaml', 'twig', 'js'];

    /**
     * Registers the plugin bundle until the installation model of #2757 decides how plugins are enabled; Symfony
     * generates `config/reference.php` from the enabled bundles, so it holds the configuration `ed_visit:`.
     */
    private const array APPLICATION_FILES_NAMING_THE_PLUGIN = ['/config/bundles.php', '/config/reference.php'];

    /** Test bundles and the source of the shipped plugins. */
    private const array PLUGINS = ['/tests/Fixtures/Plugin', '/plugins/ed-visit/src'];

    /**
     * What a plugin may import from the application (#1300): the Encounter contract, the few Encounter classes
     * a schema needs to reference (the encounter entity for its Doctrine relation, the voter attributes, the
     * base-data enums, the grant repository, the department catalog, the import event), the entities and
     * enums of other contexts, and their documented extension points, among them the Statistics page API for a
     * plugin's statistics page (filter, period and analysis context, time series, query keys) and the fixture API
     * for its synthetic data.
     */
    private const array ALLOWED = [
        'App\\Encounter\\Contract\\',
        // The marker of plugin bundles (ADR 057).
        'App\\Plugin\\Contract\\',
        \App\Encounter\Domain\Entity\Encounter::class,
        \App\Encounter\Application\Security\EncounterAttribute::class,
        \App\Encounter\Domain\Enum\AnchorSource::class,
        \App\Encounter\Domain\Enum\CaseStatus::class,
        \App\Encounter\Domain\Enum\EncounterGrantAction::class,
        \App\Encounter\Domain\Enum\EncounterInsertOutcome::class,
        \App\Encounter\Domain\Enum\Sex::class,
        \App\Encounter\Application\Contract\DepartmentCatalogInterface::class,
        \App\Encounter\Application\Contract\EncounterAccessGrantRepositoryInterface::class,
        \App\Encounter\Application\Event\EncountersImported::class,
        'App\\Allocation\\Domain\\Entity\\',
        'App\\Allocation\\Domain\\Enum\\',
        'App\\Allocation\\Application\\Explore\\',
        // Range of a documented variable in the Explore data catalog (#1415).
        \App\Allocation\Application\DTO\DataCatalog\ValueRange::class,
        'App\\Allocation\\Application\\Hospital\\MyHospitals\\Action\\',
        'App\\Import\\Domain\\Entity\\',
        'App\\Import\\Domain\\Enum\\',
        \App\Import\Application\Event\ImportCompleted::class,
        \App\Import\Application\Contracts\ImportDataRemoverInterface::class,
        // Carry-over of match decisions on reprocess (ADR 050, #2108).
        \App\Import\Application\Contracts\ImportRerunParticipantInterface::class,
        \App\Import\Application\Contracts\ImportDetailSectionProviderInterface::class,
        \App\Import\Application\DTO\ImportDetailSection::class,
        \App\Allocation\Application\Identity\AllocationIdentityKey::class,
        'App\\User\\Domain\\Entity\\',
        \App\User\Domain\Security\UserRole::class,
        'App\\Shared\\Application\\Navigation\\',
        // Foreign keys to `user` in the plugin's tables, for the personal data overview (ADR 052 amendment of #2464).
        \App\Shared\Application\PersonalData\PersonalDataReferenceProviderInterface::class,
        'App\\Shared\\Application\\DataTable\\',
        'App\\Shared\\UI\\Twig\\DataTable\\',
        \App\Shared\UI\Http\DataTablePreferenceQueryState::class,
        // One rule for --from/--to/--days in every console command, plugin commands included (#953, D14).
        \App\Shared\UI\Console\Input\DayRange::class,
        'App\\Shared\\Infrastructure\\Audit\\',
        \App\Allocation\Application\Contracts\HospitalLookupInterface::class,
        \App\Statistics\Application\DTO\StatisticsFilter::class,
        \App\Statistics\Application\DTO\StatisticsFilterScope::class,
        \App\Statistics\Application\StatisticsPeriodResolver::class,
        \App\Statistics\Application\StatisticsQueryKeys::class,
        \App\Statistics\Application\TimeSeries\TimeSeriesAxisFiller::class,
        \App\Statistics\Application\TimeSeries\TimeSeriesGrainResolver::class,
        \App\Statistics\UI\Http\Controller\AnalysisContextScopeMode::class,
        \App\Statistics\UI\Http\Controller\AnalysisContextViewModelFactory::class,
        \App\Statistics\UI\Http\Controller\OverviewPeriodViewModelFactory::class,
        \App\Statistics\UI\Http\Controller\StatisticsFilterValueResolver::class,
        // Fixture API for a plugin's synthetic data (dev, test and demo only, #1300).
        \App\DataFixtures\Allocation\FixtureHospitals::class,
        \App\DataFixtures\Allocation\PatternAllocationFixture::class,
        \App\DataFixtures\FixtureVolumeResolver::class,
        \App\DataFixtures\Generator\Application\ImportBatchPlanner::class,
        \App\DataFixtures\Generator\Infrastructure\Random\RandomStreams::class,
        \App\DataFixtures\Purger\FixturePurgeParticipantInterface::class,
        \App\Encounter\Domain\Entity\EncounterAccessGrant::class,
        \App\Encounter\Domain\Entity\EncounterImport::class,
        \App\Import\Domain\ValueObject\ImportDataCoverage::class,
        'App\\Tests\\Fixtures\\Plugin\\',
    ];

    public function testPluginsImportOnlyThePluginApiOfTheApplication(): void
    {
        $violations = [];
        $files = array_merge(...array_map($this->phpFiles(...), self::PLUGINS));
        foreach ($files as $file) {
            preg_match_all(self::APP_IMPORT, (string) file_get_contents($file), $matches);
            foreach ($matches[1] as $import) {
                if (!$this->allowed($import)) {
                    $violations[] = substr($file, \strlen($this->root())).': '.$import;
                }
            }
        }

        foreach (self::PLUGINS as $directory) {
            self::assertNotEmpty($this->phpFiles($directory), $directory);
        }
        self::assertSame([], $violations);
    }

    public function testTheApplicationNamesNoPlugin(): void
    {
        $violations = [];
        foreach ($this->phpFiles('/src') as $file) {
            // Class and namespace references; the schema name `inpatient_stay` may appear in docs as an example.
            if (1 === preg_match('/InpatientStay|Fixtures\\\\Plugin|Cois\\\\Plugin/', (string) file_get_contents($file))) {
                $violations[] = substr($file, \strlen($this->root()));
            }
        }

        self::assertSame([], $violations);
    }

    /**
     * The application reaches the plugin only through its extension points (#1375, ADR 057): no code or configuration
     * in `src/` and `config/` names a route, a table, a parameter or a class of the ED visit plugin, so the application works the
     * same when the plugin is installed through Composer or missing (#2464). Comments may name them as examples.
     */
    public function testTheApplicationNamesNoRouteTableParameterOrClassOfTheEdVisitPlugin(): void
    {
        $names = [...$this->pluginRoutes(), ...$this->pluginTables()];
        $pattern = '/\b(?:'.implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), $names)).')\b|'.self::PLUGIN_PARAMETER.'|'.trim(self::PLUGIN_NAMESPACE, '/').'/';

        $violations = [];
        foreach (self::APPLICATION as $directory) {
            foreach ($this->files($directory, self::APPLICATION_FILE_TYPES) as $file) {
                $path = substr($file, \strlen($this->root()));
                if (\in_array($path, self::APPLICATION_FILES_NAMING_THE_PLUGIN, true)) {
                    continue;
                }
                if (preg_match_all($pattern, $this->withoutComments($file), $matches) > 0) {
                    $violations[] = $path.': '.implode(', ', array_unique($matches[0]));
                }
            }
        }

        self::assertNotEmpty($this->pluginRoutes());
        self::assertNotEmpty($this->pluginTables());
        self::assertSame([], $violations);
    }

    public function testCommentsDoNotCountAsNamingThePlugin(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'boundary').'.php';
        file_put_contents($file, "<?php\n/** Example schema `ed_visit`. */\n// encounter_match\n\$table = 'ed_visit';\n");

        try {
            $code = $this->withoutComments($file);
        } finally {
            unlink($file);
        }

        self::assertSame(1, substr_count($code, 'ed_visit'));
        self::assertStringNotContainsString('encounter_match', $code);
    }

    /**
     * The core tests run against the test bundle, not against the ED visit plugin (#2714, #2731), so the plugin can
     * live in its own repository with its own tests (#2464). Allowed: the tests of the application without the
     * plugin, their kernels, this test and the migration path test, which name the plugin on purpose.
     */
    public function testTheCoreTestsUseNoCodeOrTableOfTheEdVisitPlugin(): void
    {
        $violations = [];
        foreach ($this->phpFiles('/tests') as $file) {
            $path = substr($file, \strlen($this->root()));
            if (array_any(self::CORE_TESTS_NAMING_THE_PLUGIN, static fn (string $allowed): bool => str_starts_with($path, $allowed))) {
                continue;
            }
            $source = (string) file_get_contents($file);
            if (1 === preg_match(self::PLUGIN_NAMESPACE, $source) || 1 === preg_match(self::PLUGIN_TABLE_SQL, $source)) {
                $violations[] = $path;
            }
        }

        self::assertSame([], $violations);
    }

    /**
     * No file of the core tests (PHP, JavaScript, JSON, fixtures) reads a file of the ED visit plugin by its path
     * (#2731); the plugin's files are not there once it is installed through Composer (#2464).
     */
    public function testTheCoreTestFilesNameNoPathOfTheEdVisitPlugin(): void
    {
        $violations = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root().'/tests', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }
            $path = substr($file->getPathname(), \strlen($this->root()));
            if (array_any(self::CORE_TESTS_NAMING_THE_PLUGIN, static fn (string $allowed): bool => str_starts_with($path, $allowed))) {
                continue;
            }
            if (str_contains((string) file_get_contents($file->getPathname()), self::PLUGIN_PATH)) {
                $violations[] = $path;
            }
        }

        sort($violations);
        self::assertSame([], $violations);
    }

    #[DataProvider('pluginTableTexts')]
    public function testThePluginTablePatternFindsQueriesOnly(string $text, int $expected, string $message): void
    {
        $found = preg_match(self::PLUGIN_TABLE_SQL, $text);

        self::assertSame($expected, $found, $message);
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function pluginTableTexts(): iterable
    {
        yield 'query' => ['SELECT 1 FROM ed_visit WHERE encounter_id = ?', 1, 'The pattern finds a query.'];
        yield 'docs' => ['the ED matching history (`encounter_match`)', 0, 'Docs may name the tables.'];
    }

    public function testThePluginNamespacePatternFindsCodeButNotPaths(): void
    {
        $found = [
            preg_match(self::PLUGIN_NAMESPACE, "use Cois\\Plugin\\EdVisit\\Tests\\Support\\MatchingDataFixtures;\n"),
            preg_match(self::PLUGIN_NAMESPACE, ' * plugins/ed-visit/tests/Unit/Support/EdVisitFileBuilderTest.'),
        ];

        self::assertSame([1, 0], $found);
    }

    public function testThePatternFindsAForbiddenImport(): void
    {
        $source = "use App\\Allocation\\Domain\\Entity\\Hospital;\n";

        $found = preg_match_all(self::APP_IMPORT, $source);

        self::assertSame(1, $found);
    }

    #[DataProvider('imports')]
    public function testTheAllowListAcceptsExactNamesAndPrefixesOnly(string $import, bool $expected): void
    {
        $allowed = $this->allowed($import);

        self::assertSame($expected, $allowed);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function imports(): iterable
    {
        yield 'class under an allowed prefix' => [\App\Encounter\Contract\Import\SchemaWriteResult::class, true];
        yield 'allowed exact name' => [\App\Encounter\Domain\Entity\Encounter::class, true];
        yield 'class sharing the start of an exact name' => [\App\Encounter\Domain\Entity\EncounterKeyState::class, false];
        yield 'class outside the allow list' => [\App\Encounter\Infrastructure\Assignment\EncounterAssignments::class, false];
    }

    /**
     * Route names of the plugin's controllers: literal names in `#[Route]` and the `ROUTE` constants they use.
     *
     * @return list<string>
     */
    private function pluginRoutes(): array
    {
        $routes = [];
        foreach ($this->phpFiles('/plugins/ed-visit/src') as $file) {
            preg_match_all("/#\\[Route\\([^\\]]*?name: '([^']+)'|const string ROUTE = '([^']+)'/", (string) file_get_contents($file), $matches);
            $routes = [...$routes, ...array_filter($matches[1]), ...array_filter($matches[2])];
        }

        return array_values(array_unique($routes));
    }

    /**
     * Tables of the plugin: those its entities map and those its migrations create.
     *
     * @return list<string>
     */
    private function pluginTables(): array
    {
        $tables = [];
        foreach ([...$this->phpFiles('/plugins/ed-visit/src'), ...$this->phpFiles('/plugins/ed-visit/migrations')] as $file) {
            preg_match_all("/#\\[ORM\\\\Table\\(name: '([a-z_]+)'|CREATE TABLE ([a-z_]+)/", (string) file_get_contents($file), $matches);
            $tables = [...$tables, ...array_filter($matches[1]), ...array_filter($matches[2])];
        }

        return array_values(array_unique($tables));
    }

    /**
     * The file without its comments: PHP doc and line comments, Twig comments, YAML and JavaScript comment lines and
     * JavaScript block comments.
     */
    private function withoutComments(string $file): string
    {
        $source = (string) file_get_contents($file);

        return match (pathinfo($file, \PATHINFO_EXTENSION)) {
            'php' => implode('', array_map(
                static fn (array|string $token): string => \is_string($token) ? $token : (\in_array($token[0], [\T_COMMENT, \T_DOC_COMMENT], true) ? '' : $token[1]),
                token_get_all($source),
            )),
            'twig' => (string) preg_replace('/\{#.*?#\}/s', '', $source),
            'yaml' => (string) preg_replace('/(^|\s)#.*$/m', '$1', $source),
            'js' => (string) preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', $source),
            default => $source,
        };
    }

    private function allowed(string $import): bool
    {
        return array_any(self::ALLOWED, fn (string $allowed): bool => str_ends_with($allowed, '\\') ? str_starts_with($import, $allowed) : $import === $allowed);
    }

    /**
     * @return list<string>
     */
    private function phpFiles(string $directory): array
    {
        return $this->files($directory, ['php']);
    }

    /**
     * @param list<string> $extensions
     *
     * @return list<string>
     */
    private function files(string $directory, array $extensions): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root().$directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && \in_array($file->getExtension(), $extensions, true)) {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    private function root(): string
    {
        return \dirname(__DIR__, 4);
    }
}
