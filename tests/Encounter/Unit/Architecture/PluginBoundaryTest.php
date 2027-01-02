<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Architecture;

use App\Plugin\Contract\PluginApiSurface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Encounter schema plugins use only the plugin API of the application (ADR 057, the classes listed in PluginApiSurface), and the
 * application knows no plugin. It always checks the test bundles; the CI of a plugin runs it with the plugin in
 * `plugins/`, which is then checked as well. Deptrac reports the same rule (layer Encounter_Plugin)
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

    /** Core tests that may name the ED visit plugin (#2714). */
    private const array CORE_TESTS_NAMING_THE_PLUGIN = [
        '/tests/Encounter/Unit/Architecture/PluginBoundaryTest.php',
    ];

    /** The directory of the ED visit plugin, as a path in a file of the core tests would name it. */
    private const string PLUGIN_PATH = 'plugins/ed-visit';

    /** Directories of the application that must not name a route, table or class of a plugin (#2464). */
    private const array APPLICATION = ['/src', '/config'];

    /** File types in those directories. */
    private const array APPLICATION_FILE_TYPES = ['php', 'yaml', 'twig', 'js'];

    /**
     * Symfony Flex registers the bundle of a plugin in `config/bundles.php`, and Symfony generates
     * `config/reference.php` from the enabled bundles. EdVisitTables lists the tables that the migrations of the
     * application still create (until #2755).
     */
    private const array APPLICATION_FILES_NAMING_THE_PLUGIN = ['/config/bundles.php', '/config/reference.php', '/src/Encounter/Infrastructure/Database/EdVisitTables.php'];

    private const string TEST_BUNDLE_DIRECTORY = '/tests/Fixtures/Plugin';

    /** The test bundles may import their own classes. */
    private const string TEST_BUNDLES = 'App\\Tests\\Fixtures\\Plugin\\';

    public function testPluginsImportOnlyThePluginApiOfTheApplication(): void
    {
        $violations = [];
        $files = $this->filesIn([self::TEST_BUNDLE_DIRECTORY, ...$this->pluginFolders('src')]);
        foreach ($files as $file) {
            preg_match_all(self::APP_IMPORT, (string) file_get_contents($file), $matches);
            foreach ($matches[1] as $import) {
                if (!$this->allowed($import)) {
                    $violations[] = substr($file, \strlen($this->root())).': '.$import;
                }
            }
        }

        self::assertNotEmpty($files);
        self::assertSame([], $violations);
    }

    /**
     * The plugin's tests use only the plugin API, the fixture API and the test support of the application (#2897), so
     * a new use of a core test helper or core class is listed in PluginApiSurface::TEST_SUPPORT first.
     */
    public function testPluginTestsImportOnlyThePluginApiAndTheTestSupport(): void
    {
        $violations = [];
        foreach ($this->filesIn($this->pluginFolders('tests')) as $file) {
            preg_match_all(self::APP_IMPORT, (string) file_get_contents($file), $matches);
            foreach ($matches[1] as $import) {
                if (!$this->allowed($import) && !$this->listed($import, PluginApiSurface::TEST_SUPPORT)) {
                    $violations[] = substr($file, \strlen($this->root())).': '.$import;
                }
            }
        }

        self::assertSame([], $violations);
    }

    public function testEveryDocumentedClassAndNamespaceExists(): void
    {
        $missing = [];
        foreach ([...PluginApiSurface::phpEntries(), ...PluginApiSurface::EXCLUDED_CLASSES, ...PluginApiSurface::TEST_SUPPORT] as $entry) {
            $exists = str_ends_with($entry, '\\')
                ? is_dir($this->root().'/'.(str_starts_with($entry, 'App\\Tests\\') ? 'tests/'.str_replace('\\', '/', substr($entry, \strlen('App\\Tests\\'))) : 'src/'.str_replace('\\', '/', substr($entry, \strlen('App\\')))))
                : class_exists($entry) || interface_exists($entry) || enum_exists($entry) || trait_exists($entry);
            if (!$exists) {
                $missing[] = $entry;
            }
        }

        self::assertSame([], $missing);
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
     * in `src/` and `config/` names a route or a table of a plugin, or a parameter or a class of the ED visit plugin, so the application works the
     * same when the plugin is installed through Composer or missing (#2464). Comments may name them as examples.
     */
    public function testTheApplicationNamesNoRouteTableParameterOrClassOfAPlugin(): void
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
     * live in its own repository with its own tests (#2464). Allowed: this test, which names the plugin on
     * purpose.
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
        yield 'internal class under an allowed prefix' => [\App\Allocation\Application\ReferenceCatalog\Import\ImportPlanBuilder::class, false];
        yield 'audit context of the application' => [\App\Shared\Infrastructure\Audit\AuditContext::class, false];
    }

    /**
     * Route names of the plugins' controllers: literal names in `#[Route]` and the `ROUTE` constants they use.
     *
     * @return list<string>
     */
    private function pluginRoutes(): array
    {
        $routes = [];
        foreach ($this->filesIn([self::TEST_BUNDLE_DIRECTORY, ...$this->pluginFolders('src')]) as $file) {
            preg_match_all("/#\\[Route\\([^\\]]*?name: '([^']+)'|const string ROUTE = '([^']+)'/", (string) file_get_contents($file), $matches);
            $routes = [...$routes, ...array_filter($matches[1]), ...array_filter($matches[2])];
        }

        return array_values(array_unique($routes));
    }

    /**
     * Tables of the plugins: those their entities map and those their migrations create.
     *
     * @return list<string>
     */
    private function pluginTables(): array
    {
        $tables = [];
        foreach ($this->filesIn([self::TEST_BUNDLE_DIRECTORY, ...$this->pluginFolders('src'), ...$this->pluginFolders('migrations')]) as $file) {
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
        return $this->listed($import, [...PluginApiSurface::phpEntries(), self::TEST_BUNDLES])
            && !\in_array($import, PluginApiSurface::EXCLUDED_CLASSES, true)
            && !$this->isInternal($import);
    }

    /**
     * @param list<string> $entries
     */
    private function listed(string $import, array $entries): bool
    {
        return array_any($entries, static fn (string $entry): bool => str_ends_with($entry, '\\') ? str_starts_with($import, $entry) : $import === $entry);
    }

    /** A class marked `@internal` is not part of the plugin API, even in a listed namespace (#2882). */
    private function isInternal(string $import): bool
    {
        if (!class_exists($import) && !interface_exists($import) && !enum_exists($import) && !trait_exists($import)) {
            return false;
        }

        return str_contains((string) new \ReflectionClass($import)->getDocComment(), '@internal');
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

    /**
     * @param list<string> $directories
     *
     * @return list<string>
     */
    private function filesIn(array $directories): array
    {
        return array_merge([], ...array_map($this->phpFiles(...), $directories));
    }

    /**
     * The folders with this name of the plugins in `plugins/`; the repository of the application has none.
     *
     * @return list<string>
     */
    private function pluginFolders(string $name): array
    {
        return array_map(
            fn (string $folder): string => substr($folder, \strlen($this->root())),
            glob($this->root().'/plugins/*/'.$name, \GLOB_ONLYDIR) ?: [],
        );
    }

    private function root(): string
    {
        return \dirname(__DIR__, 4);
    }
}
