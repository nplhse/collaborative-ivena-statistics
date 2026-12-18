<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\UI\DataPrep;

use App\Encounter\Application\Dimension\EncounterDimensionRegistry;
use App\Encounter\Contract\DataPrep\DataPrepCatalog;
use App\Encounter\Contract\DataPrep\DataPrepContributionInterface;
use App\Encounter\Contract\DataPrep\DataPrepLocalMap;
use App\Encounter\Contract\DataPrep\DataPrepReview;
use App\Encounter\UI\DataPrep\DataPrepContributions;
use App\Tests\Encounter\Doubles\StubDataPrepContribution;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayDataPrepContribution;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayDimension;
use App\Tests\Support\Encounter\Probe\ProbeDimension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The registry of data preparation contributions (#1301): order by schema, never by registration; validation of
 * what a contribution brings. Script check: DataPrepToolRendererTest; no tool without contributions:
 * HideDataPrepWithoutContributionsListenerTest and tests/Encounter/Unit/UI/Navigation/DataPrepToolProviderTest.php.
 */
final class DataPrepContributionsTest extends TestCase
{
    private const string DIRECTORY = '/encounter-data-prep-contributions-test';

    private string $directory;

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().self::DIRECTORY;
        $this->removeDirectory();
        mkdir($this->directory);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->removeDirectory();
    }

    /**
     * @param list<string> $order
     */
    #[DataProvider('registrationOrders')]
    public function testProfilesAreOrderedBySchemaWhateverTheRegistrationOrder(array $order): void
    {
        $contributions = $this->registry($this->probeAndStay($order));

        $profiles = $contributions->profiles();

        self::assertSame(['inpatient-poc', 'probe-a', 'probe-b'], array_column($profiles, 'id'));
    }

    /**
     * @param list<string> $order
     */
    #[DataProvider('registrationOrders')]
    public function testSchemasAreOrderedBySchemaWhateverTheRegistrationOrder(array $order): void
    {
        $contributions = $this->registry($this->probeAndStay($order));

        $schemas = $contributions->schemas();

        self::assertSame(['inpatient_stay', 'probe'], array_keys($schemas));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function registrationOrders(): iterable
    {
        yield 'probe first' => [['probe', 'inpatient_stay']];
        yield 'inpatient_stay first' => [['inpatient_stay', 'probe']];
    }

    public function testTheSchemaGetsTheKeyRulesOfTheDimension(): void
    {
        $contributions = $this->registry([new InpatientStayDataPrepContribution()]);

        $schemas = $contributions->schemas();

        self::assertSame(new InpatientStayDimension()->keyRules(1)->toArray(), $schemas['inpatient_stay']['keys']);
    }

    public function testTheSchemaKeepsTheFieldsOfItsFile(): void
    {
        $contributions = $this->registry([new InpatientStayDataPrepContribution()]);

        $schemas = $contributions->schemas();

        self::assertSame('stay_fingerprint', $schemas['inpatient_stay']['fields'][0]['name'] ?? null);
    }

    public function testASchemaFileWithItsOwnKeyRulesIsRefused(): void
    {
        $contributions = $this->registry([$this->contribution('probe', schemaExtra: ['keys' => []])]);

        $this->expectExceptionMessageIsOrContains('must not contain key rules');

        $contributions->schemas();
    }

    public function testASchemaFileOfAnotherSchemaIsRefused(): void
    {
        $contributions = $this->registry([$this->contribution('probe', schemaExtra: ['schema' => 'inpatient_stay'])]);

        $this->expectExceptionMessageIsOrContains('does not describe a version of schema "probe"');

        $contributions->schemas();
    }

    public function testAProfileOfAnotherSchemaIsRefused(): void
    {
        $contributions = $this->registry([$this->contribution('probe', profiles: ['probe-a'], profileSchema: 'inpatient_stay')]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('does not belong to schema "probe"');

        $contributions->profiles();
    }

    public function testDuplicateProfileIdsAreRefused(): void
    {
        $contributions = $this->registry([new InpatientStayDataPrepContribution(), $this->contribution('probe', profiles: ['inpatient-poc'])]);

        $this->expectExceptionMessageIsOrContains('Two data preparation profiles with id "inpatient-poc"');

        $contributions->profiles();
    }

    public function testCatalogIdsAreUnique(): void
    {
        $catalog = new DataPrepCatalog('shared', [], 'route');
        $contributions = $this->registry([$this->contribution('probe', catalogs: [$catalog]), $this->contribution('inpatient_stay', catalogs: [$catalog])]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('"shared"');

        $contributions->catalogs();
    }

    public function testOnlyOneContributionMayDefineALocalMap(): void
    {
        $map = new DataPrepLocalMap('t', 'e', 'r');
        $contributions = $this->registry([$this->contribution('probe', localMap: $map), $this->contribution('inpatient_stay', localMap: $map)]);

        $this->expectExceptionMessageIsOrContains('Only one data preparation contribution may define a local map');

        $contributions->localMap();
    }

    public function testTheOneLocalMapIsTheTools(): void
    {
        $map = new DataPrepLocalMap('t', 'e', 'r');
        $contributions = $this->registry([$this->contribution('probe', localMap: $map), new InpatientStayDataPrepContribution()]);

        $localMap = $contributions->localMap();

        self::assertSame($map, $localMap);
    }

    public function testWithoutALocalMapTheToolHasNone(): void
    {
        $contributions = $this->registry([new InpatientStayDataPrepContribution()]);

        $localMap = $contributions->localMap();

        self::assertNull($localMap);
    }

    public function testTheReviewsOfTheContributionsAreListedBySchema(): void
    {
        $probe = new DataPrepReview('app_probe_review', new TranslatableMessage('probe.review'));
        $contributions = $this->registry([$this->contribution('probe', review: $probe), new InpatientStayDataPrepContribution(), $this->contribution('alpha')]);

        $routes = array_map(static fn (DataPrepReview $review): string => $review->route, $contributions->reviews());

        self::assertSame(['app_explore_inpatient_stays', 'app_probe_review'], $routes);
    }

    public function testUnreadableFilesAreReported(): void
    {
        $contributions = $this->registry([]);

        $this->expectExceptionMessageIsOrContains('Cannot read data preparation file');

        $contributions->read($this->directory.'/missing.json');
    }

    public function testTwoContributionsForOneSchemaAreRefused(): void
    {
        $this->expectExceptionMessageIsOrContains('Two data preparation contributions for schema "inpatient_stay"');

        $this->registry([new InpatientStayDataPrepContribution(), new InpatientStayDataPrepContribution()]);
    }

    public function testWithoutContributionsTheRegistryIsEmpty(): void
    {
        $contributions = $this->registry([]);

        $empty = $contributions->isEmpty();

        self::assertTrue($empty);
    }

    /**
     * @param list<string> $order schema names, `probe` with profiles `probe-b` and `probe-a`
     *
     * @return list<DataPrepContributionInterface>
     */
    private function probeAndStay(array $order): array
    {
        $contributions = [
            'probe' => $this->contribution('probe', profiles: ['probe-b', 'probe-a']),
            'inpatient_stay' => new InpatientStayDataPrepContribution(),
        ];

        return array_map(static fn (string $schema): DataPrepContributionInterface => $contributions[$schema], $order);
    }

    /**
     * @param list<DataPrepContributionInterface> $contributions
     */
    private function registry(array $contributions): DataPrepContributions
    {
        return new DataPrepContributions($contributions, new EncounterDimensionRegistry([new InpatientStayDimension(), new ProbeDimension()]));
    }

    /**
     * @param list<string>          $profiles
     * @param array<string, mixed>  $schemaExtra
     * @param list<DataPrepCatalog> $catalogs
     */
    private function contribution(string $schema, array $profiles = [], ?string $profileSchema = null, array $schemaExtra = [], array $catalogs = [], ?DataPrepLocalMap $localMap = null, ?DataPrepReview $review = null): DataPrepContributionInterface
    {
        return StubDataPrepContribution::inDirectory($this->directory, $schema, $profiles, $profileSchema, $schemaExtra, $catalogs, $localMap, review: $review);
    }

    private function removeDirectory(): void
    {
        array_map(unlink(...), glob($this->directory.'/*') ?: []);
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }
}
