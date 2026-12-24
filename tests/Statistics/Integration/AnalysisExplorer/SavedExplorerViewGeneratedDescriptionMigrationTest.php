<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\AnalysisExplorer;

use App\Statistics\AnalysisExplorer\Application\ExplorerDescriptionFactory;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ChartPresentationType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\DependencyFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * #2155: stored descriptions of saved user views that are exactly an earlier generated text are rewritten to the
 * current generated text (#2147, #2153, #2154). Hand-written texts, unknown labels and system views stay as they are.
 */
#[ResetDatabase]
final class SavedExplorerViewGeneratedDescriptionMigrationTest extends KernelTestCase
{
    private const string MIGRATION = 'DoctrineMigrations\\Version20261206151813';

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function rewrittenDescriptions(): iterable
    {
        yield 'EN breakdown, whole title' => ['allocations', 'Allocation counts grouped by Allocations by Gender.', 'Allocation counts grouped by gender.'];
        yield 'EN hospitals, whole title' => ['hospitals', 'Allocation counts grouped by Hospitals by Care tier.', 'Hospitals grouped by care tier.'];
        yield 'EN over time, whole title' => ['allocations', 'Monthly allocation counts by Allocations by Urgency, shown as grouped bar chart.', 'Monthly allocation counts by urgency, shown as grouped bar chart.'];
        yield 'EN by period, whole title' => ['allocations', 'Allocation counts by Allocations by Hospital cohort (allocation), grouped by Quarter.', 'Allocation counts by hospital cohort (allocation), grouped by Quarter.'];
        yield 'EN breakdown, heading label' => ['allocations', 'Allocation counts grouped by Age group.', 'Allocation counts grouped by age group.'];
        yield 'EN hospitals, heading label' => ['hospitals', 'Allocation counts grouped by Care tier.', 'Hospitals grouped by care tier.'];
        yield 'EN over time, heading label' => ['allocations', 'Yearly allocation counts by Transport type, shown as line chart.', 'Yearly allocation counts by transport type, shown as line chart.'];
        yield 'DE breakdown, whole title' => ['allocations', 'Zuweisungszahlen gruppiert nach Zuweisungen nach Geschlecht.', 'Zuweisungszahlen gruppiert nach Geschlecht.'];
        yield 'DE hospitals, whole title' => ['hospitals', 'Zuweisungszahlen gruppiert nach Krankenhäuser nach Größe.', 'Krankenhäuser gruppiert nach Größe.'];
        yield 'DE over time, whole title' => ['allocations', 'Monatliche Zuweisungszahlen nach Zuweisungen nach Dringlichkeit, dargestellt als Balkendiagramm.', 'Monatliche Zuweisungszahlen nach Dringlichkeit, dargestellt als Balkendiagramm.'];
        yield 'DE by period, whole title' => ['allocations', 'Zuweisungszahlen nach Zuweisungen nach Abteilung, gruppiert nach Quartal.', 'Zuweisungszahlen nach Abteilung, gruppiert nach Quartal.'];
        yield 'DE hospitals, heading label' => ['hospitals', 'Zuweisungszahlen gruppiert nach Versorgungsstufe.', 'Krankenhäuser gruppiert nach Versorgungsstufe.'];
    }

    #[DataProvider('rewrittenDescriptions')]
    public function testUpRewritesAnEarlierGeneratedDescription(string $dataSource, string $stored, string $expected): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        $this->insertView($connection, 'view', $dataSource, $stored);

        $this->migrateUp($connection);

        self::assertSame($expected, $this->description($connection, 'view'));
    }

    /**
     * The rewritten text is what the explorer generates today for the same analysis, so the view no longer counts as
     * edited by hand.
     *
     * @return iterable<string, array{string, string, string, AnalysisDimensionKey, ?AnalysisDimensionGrain}>
     */
    public static function currentlyGeneratedDescriptions(): iterable
    {
        yield 'EN breakdown' => ['en', 'allocations', 'Allocation counts grouped by Allocations by Gender.', AnalysisDimensionKey::Gender, null];
        yield 'EN hospitals' => ['en', 'hospitals', 'Allocation counts grouped by Hospitals by Care tier.', AnalysisDimensionKey::HospitalTier, null];
        yield 'EN by period' => ['en', 'allocations', 'Allocation counts by Allocations by Department, grouped by Quarter.', AnalysisDimensionKey::Department, AnalysisDimensionGrain::Quarter];
        yield 'DE breakdown' => ['de', 'allocations', 'Zuweisungszahlen gruppiert nach Zuweisungen nach Geschlecht.', AnalysisDimensionKey::Gender, null];
        yield 'DE hospitals' => ['de', 'hospitals', 'Zuweisungszahlen gruppiert nach Krankenhäuser nach Größe.', AnalysisDimensionKey::HospitalSize, null];
        yield 'DE by period' => ['de', 'allocations', 'Zuweisungszahlen nach Zuweisungen nach Abteilung, gruppiert nach Quartal.', AnalysisDimensionKey::Department, AnalysisDimensionGrain::Quarter];
    }

    #[DataProvider('currentlyGeneratedDescriptions')]
    public function testUpRewritesToTheCurrentlyGeneratedDescription(string $locale, string $dataSource, string $stored, AnalysisDimensionKey $row, ?AnalysisDimensionGrain $columnGrain): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        $this->insertView($connection, 'view', $dataSource, $stored);
        $translator = self::getContainer()->get('translator');
        self::assertInstanceOf(LocaleAwareInterface::class, $translator);
        $translator->setLocale($locale);
        $generated = self::getContainer()->get(ExplorerDescriptionFactory::class)->descriptionForAxes(
            AnalysisAxisRef::breakdown($row->value),
            $columnGrain instanceof AnalysisDimensionGrain ? AnalysisAxisRef::time($columnGrain) : null,
            ChartPresentationType::Bar,
            AnalysisDataSourceKey::from($dataSource),
            AnalysisMetricKey::defaultFor(AnalysisDataSourceKey::from($dataSource)),
        );

        $this->migrateUp($connection);

        self::assertSame($generated, $this->description($connection, 'view'));
    }

    /**
     * @return iterable<string, array{string, ?string, bool}>
     */
    public static function keptDescriptions(): iterable
    {
        yield 'hand-written' => ['allocations', 'My weekly check of the gender split.', false];
        yield 'unknown label in a generated form' => ['allocations', 'Allocation counts grouped by Allocations by my own idea.', false];
        yield 'current EN text' => ['allocations', 'Allocation counts grouped by gender.', false];
        yield 'current DE text' => ['allocations', 'Zuweisungszahlen gruppiert nach Geschlecht.', false];
        yield 'current EN hospitals text' => ['hospitals', 'Hospitals grouped by care tier.', false];
        yield 'no description' => ['allocations', null, false];
        yield 'system view' => ['allocations', 'Allocation counts grouped by Allocations by Gender.', true];
    }

    #[DataProvider('keptDescriptions')]
    public function testUpKeepsOtherDescriptions(string $dataSource, ?string $stored, bool $isSystem): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        $this->insertView($connection, 'view', $dataSource, $stored, $isSystem);

        $this->migrateUp($connection);

        self::assertSame($stored, $this->description($connection, 'view'));
    }

    private function migrateUp(Connection $connection): void
    {
        $dependencyFactory = self::getContainer()->get('doctrine.migrations.dependency_factory');
        self::assertInstanceOf(DependencyFactory::class, $dependencyFactory);
        self::assertTrue($dependencyFactory->getMigrationRepository()->hasMigration(self::MIGRATION));

        $migration = $dependencyFactory->getMigrationFactory()->createVersion(self::MIGRATION);
        $migration->up(new Schema());

        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
    }

    private function insertView(Connection $connection, string $slug, string $dataSource, ?string $description, bool $isSystem = false): void
    {
        $config = [
            'schemaVersion' => 5,
            'dataSource' => $dataSource,
            'query' => ['rows' => ['dimension' => 'gender'], 'filters' => []],
            'presentation' => ['chartType' => 'bar'],
        ];

        $connection->insert('saved_explorer_view', [
            'slug' => $slug,
            'title' => $slug,
            'description' => $description,
            'category' => $dataSource,
            'config_json' => json_encode($config, \JSON_THROW_ON_ERROR),
            'is_system' => $isSystem ? 'true' : 'false',
            'visibility' => 'private',
            'created_at' => '2026-12-06 12:00:00',
            'updated_at' => '2026-12-06 12:00:00',
        ]);
    }

    private function description(Connection $connection, string $slug): ?string
    {
        $description = $connection->fetchOne('SELECT description FROM saved_explorer_view WHERE slug = ?', [$slug]);
        self::assertTrue(null === $description || \is_string($description));

        return $description;
    }
}
