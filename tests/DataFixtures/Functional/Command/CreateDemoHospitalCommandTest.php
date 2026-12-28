<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Functional\Command;

use App\Allocation\Application\Contracts\HospitalIsochroneStoreInterface;
use App\Allocation\Application\Contracts\PreparedLocationStoreInterface;
use App\Allocation\Application\Hospital\IsochroneOrigin;
use App\Allocation\Application\Hospital\PreparedLocation\PreparedLocation;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Geo\HospitalIsochroneFileStore;
use App\Allocation\Infrastructure\Http\OpenRouteServiceGeocodeClient;
use App\Allocation\Infrastructure\Http\OpenRouteServiceIsochroneClient;
use App\DataFixtures\FixtureVolumeResolver;
use App\DataFixtures\Generator\Application\HospitalMonthGenerator;
use App\Tests\DataFixtures\Support\GeneratedDataQueries;
use App\Tests\DataFixtures\Support\SkipsClosureVolumeRebuild;
use App\Tests\Support\DataFixtures\LoadsFixtureGroups;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The demo wizard `app:demo:hospital:create` (#791 step 4). Today is 2026-10-28, so a period of 6 months runs from
 * 2026-03 to 2026-08 and leaves 2026-09 for the CSV upload. Background messages are handled at once in tests, so the
 * run is projected and the owner notified when the command returns. Each test loads only the catalog it needs: the
 * reference catalog for a new hospital, the participating hospitals for an existing one. An annual volume of 365
 * keeps the generated dataset small: one allocation a day. The closure analysis of the six months is skipped.
 */
#[ResetDatabase]
#[ShareSetUpBeforeClassChanges]
final class CreateDemoHospitalCommandTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use GeneratedDataQueries;
    use LoadsFixtureGroups;
    use SkipsClosureVolumeRebuild;

    private const string NOW = '2026-10-28 10:00:00';

    private const string SLUG = 'wizard-test-location';

    /** @var list<string> files the test wrote outside the database, removed after it */
    private array $files = [];

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::mockTime(new \DateTimeImmutable(self::NOW));
        self::loadFixtureGroupsForTheClass(['reference']);
    }

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime(new \DateTimeImmutable(self::NOW));
        self::bootKernel();
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
    }

    public function testTheInteractiveWizardCreatesAParticipantAHospitalAndItsDataset(): void
    {
        $this->skipClosureVolumeRebuild();
        $users = $this->countRows('"user"');
        $tester = $this->tester();
        $tester->setInputs([
            'A new synthetic hospital',
            'Klinikum Demo Stadt',
            'Full',
            '500',
            '',                          // first dispatch area
            'No prepared location (fetched online when an OpenRouteService key is set)',
            '365',                       // 1 a day
            '6',
            '5',
            'yes',
        ]);

        self::assertSame(Command::SUCCESS, $tester->execute([], ['interactive' => true]), $tester->getDisplay());
        $display = $tester->getDisplay();

        $hospital = $this->connection()->fetchAssociative("SELECT id, tier, size, beds, owner_id, is_participating, participating_since, latitude FROM hospital WHERE name = 'Klinikum Demo Stadt'");
        self::assertIsArray($hospital);
        self::assertSame(['Full', 'Medium', 500, true, '2026-03-01'], [$hospital['tier'], $hospital['size'], $hospital['beds'], $hospital['is_participating'], substr((string) $hospital['participating_since'], 0, 10)], '500 beds lie in the medium band (300 to 599)');
        self::assertNull($hospital['latitude']);

        self::assertSame($users + 1, $this->countRows('"user"'), 'one participant account');
        $user = $this->connection()->fetchAssociative('SELECT username, email, roles, is_enabled, is_verified FROM "user" WHERE id = :id', ['id' => $hospital['owner_id']]);
        self::assertIsArray($user);
        self::assertSame(['demo', 'demo@demo.invalid'], [$user['username'], $user['email']], 'the first demo participant is called demo');
        self::assertTrue($user['is_enabled'] && $user['is_verified']);
        self::assertEqualsCanonicalizing(['ROLE_USER', 'ROLE_PARTICIPANT'], json_decode((string) $user['roles'], true));
        self::assertMatchesRegularExpression('/Participant password\s+Ivena!1234/', $display, 'the known demo password');
        self::assertStringContainsString('a new account "demo", password Ivena!1234', $display, 'the summary names the account');

        $hospitalId = (int) $hospital['id'];
        self::assertSame(
            ['2026-03', '2026-04', '2026-05', '2026-06', '2026-07', '2026-08'],
            $this->connection()->fetchFirstColumn("SELECT to_char(MIN(a.created_at), 'YYYY-MM') FROM allocation a JOIN import i ON i.id = a.import_id WHERE a.hospital_id = :id AND i.file_path LIKE 'synthetic/allocations/%' GROUP BY i.id ORDER BY 1", ['id' => $hospitalId]),
            'six monthly allocation imports up to the month before last',
        );
        self::assertSame(6, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM import WHERE hospital_id = :id AND file_path LIKE 'synthetic/closures/%'", ['id' => $hospitalId]), 'six monthly closure imports');
        // 365 a year are 1 a day; March to August has 184 days.
        self::assertEqualsWithDelta(184, $this->rows('allocation', $hospitalId), 60);
        self::assertGreaterThan(0, $this->rows('closure_interval', $hospitalId), '5 % closed department-hours');
        self::assertSame($this->rows('allocation', $hospitalId), $this->rows('allocation_stats_projection', $hospitalId), 'the background stage projected every allocation');

        $run = $this->connection()->fetchAssociative('SELECT id, trigger, notify, status FROM generation_run');
        self::assertIsArray($run);
        self::assertSame(['wizard', true, 'completed'], [$run['trigger'], $run['notify'], $run['status']]);
        self::assertSame(1, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM notification WHERE type = 'generation.completed' AND recipient_id = :user", ['user' => $hospital['owner_id']]), 'the participant is notified');

        foreach (['Participant', 'Hospital', 'Monthly imports', 'Allocations', 'Closures', 'Projections'] as $stage) {
            self::assertMatchesRegularExpression('/✔ '.$stage.'\s+completed/u', $display, $stage);
        }
        self::assertMatchesRegularExpression('/– Location\s+skipped\s+no map pin: no OpenRouteService key/u', $display, 'missing geodata is information, not a failure');
        self::assertStringContainsString('6/6 months', $display);
        self::assertStringContainsString('app:generate:run:show '.$run['id'], $display);
        self::assertStringContainsString('2026-09 stays free for the CSV upload', $display);
        self::assertStringContainsString('500 beds → Medium', $display);
        self::assertStringContainsString('Small 80–299, Medium 300–599, Large 600–1300', $display, 'the summary names the bed bands');
    }

    public function testAnExistingHospitalKeepsItsMasterDataAndTheDemoParticipantGetsAccess(): void
    {
        $this->skipClosureVolumeRebuild();
        self::loadFixtureGroups(['participation']);
        $id = (int) $this->connection()->fetchOne('SELECT h.id FROM hospital h WHERE h.is_participating AND h.owner_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM import i WHERE i.hospital_id = h.id) ORDER BY h.id LIMIT 1');
        self::assertGreaterThan(0, $id);
        $masterData = $this->masterData($id);

        $tester = $this->tester();
        $exitCode = $tester->execute([
            '--hospital' => (string) $id,
            '--annual-volume' => 365,
            '--months' => 6,
            '--closure-share' => 0.02,
            '--apply' => true,
            '--watch' => true,
        ], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
        self::assertSame($masterData, $this->masterData($id), 'name, tier, size, beds, location, address, owner and dispatch area stay');
        $grant = $this->connection()->fetchAssociative('SELECT g.permissions, u.username FROM hospital_access_grant g JOIN "user" u ON u.id = g.user_id WHERE g.hospital_id = :id', ['id' => $id]);
        self::assertIsArray($grant);
        self::assertSame(31, $grant['permissions'], 'view, statistics, import, export and benchmarking');
        self::assertSame('demo', $grant['username']);
        self::assertStringContainsString('This is the test environment, not the demo', $tester->getDisplay(), 'a run outside the demo environment is pointed out');
        // Background messages run at once in tests, so following the run shows it finished.
        self::assertMatchesRegularExpression('/Run\s+completed, took \d+:\d\d min/', $tester->getDisplay(), '--watch follows the run');
        self::assertMatchesRegularExpression('/Hospitals\s+█+ 1\/1 done/u', $tester->getDisplay());
        self::assertStringContainsString('Everything is done', $tester->getDisplay());
        self::assertSame(6, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM import WHERE hospital_id = :id AND file_path LIKE 'synthetic/allocations/%'", ['id' => $id]));
        self::assertStringContainsString('owner '.$masterData['owner'].' stays; both are notified', $tester->getDisplay());
        self::assertSame(
            [$masterData['owner'], $grant['username']],
            $this->connection()->fetchFirstColumn("SELECT u.username FROM notification n JOIN \"user\" u ON u.id = n.recipient_id WHERE n.type = 'generation.completed' AND n.scope_reference_id = :id ORDER BY u.id", ['id' => $id]),
            'the owner and the demo participant are each notified once',
        );
    }

    public function testWithoutApplyAndWithoutInteractionOnlyTheSummaryIsShown(): void
    {
        $before = [$this->countRows('"user"'), $this->countRows('hospital'), $this->countRows('import')];
        $tester = $this->tester();

        $exitCode = $tester->execute(['--name' => 'Kreisklinik Vorschau', '--tier' => 'basic', '--beds' => 180, '--annual-volume' => 365, '--months' => 6, '--closure-share' => 0], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
        self::assertStringContainsString('Kreisklinik Vorschau', $tester->getDisplay());
        self::assertStringContainsString('Re-run with --apply to create the participant and generate the dataset.', $this->display($tester));
        self::assertSame($before, [$this->countRows('"user"'), $this->countRows('hospital'), $this->countRows('import')]);
    }

    public function testARefusedDatasetLeavesNoAccountAndNoHospital(): void
    {
        self::loadFixtureGroups(['participation']);
        $id = (int) $this->connection()->fetchOne('SELECT id FROM hospital WHERE is_participating AND owner_id IS NOT NULL ORDER BY id LIMIT 1');
        $hospital = $this->entityManager()->find(Hospital::class, $id);
        self::assertInstanceOf(Hospital::class, $hospital);
        /** @var FixtureVolumeResolver $volumes */
        $volumes = self::getContainer()->get(FixtureVolumeResolver::class);
        /** @var HospitalMonthGenerator $generator */
        $generator = self::getContainer()->get(HospitalMonthGenerator::class);
        // Generated data in August 2026, the last month the wizard would generate.
        $generator->generate($volumes->resolve(), $hospital, '2026-08', new \DateTimeImmutable('2026-09-30'));
        $before = [$this->countRows('"user"'), $this->countRows('hospital'), $this->countRows('hospital_access_grant'), $this->countRows('import')];

        $tester = $this->tester();
        $exitCode = $tester->execute(['--hospital' => (string) $id, '--annual-volume' => 365, '--months' => 6, '--closure-share' => 0.05, '--apply' => true], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $exitCode);
        $display = $this->display($tester);
        self::assertStringContainsString('already has generated data in 2026-08', $display);
        self::assertStringContainsString('--existing=replace', $display);
        self::assertSame($before, [$this->countRows('"user"'), $this->countRows('hospital'), $this->countRows('hospital_access_grant'), $this->countRows('import')], 'the transaction was rolled back');
        self::assertSame(0, $this->countRows('generation_run'));
    }

    public function testAPreparedLocationGivesTheNewHospitalCoordinatesAndIsochronesOffline(): void
    {
        /** @var PreparedLocationStoreInterface $locations */
        $locations = self::getContainer()->get(PreparedLocationStoreInterface::class);
        $locations->save(new PreparedLocation(
            slug: self::SLUG,
            label: 'Wizard test',
            address: null,
            latitude: 50.5,
            longitude: 8.25,
            isochrones: IsochroneOrigin::withCoordinates(['type' => 'FeatureCollection', 'features' => [['type' => 'Feature', 'properties' => ['value' => 600], 'geometry' => ['type' => 'Polygon', 'coordinates' => []]]]], 50.5, 8.25),
            preparedAt: new \DateTimeImmutable('2026-10-01'),
        ));
        $this->files[] = self::getContainer()->getParameter('app.prepared_locations_dir').'/'.self::SLUG.'.json';

        $tester = $this->tester();
        $exitCode = $tester->execute([
            '--name' => 'Kreisklinik Vorbereitet',
            '--tier' => 'basic',
            '--beds' => 180,
            '--location' => self::SLUG,
            '--annual-volume' => 365,
            '--months' => 6,
            '--closure-share' => 0,
            '--apply' => true,
        ], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
        $hospital = $this->createdHospital('Kreisklinik Vorbereitet');
        self::assertSame([50.5, 8.25, 'Small'], [$hospital->getLatitude(), $hospital->getLongitude(), $hospital->getSize()?->value]);
        self::assertTrue($this->isochrones()->existsForHospital($hospital));
        self::assertSame(0, $this->rows('closure_interval', (int) $hospital->getId()), 'a closure share of 0 closes nothing');
    }

    public function testMissingIsochronesAreFetchedOnlineWhenAKeyIsSet(): void
    {
        $requests = 0;
        $client = new OpenRouteServiceIsochroneClient(new MockHttpClient(static function () use (&$requests): MockResponse {
            ++$requests;

            return new MockResponse(json_encode(['type' => 'FeatureCollection', 'features' => [['type' => 'Feature', 'properties' => ['value' => 600], 'geometry' => ['type' => 'Polygon', 'coordinates' => [[[8.2, 50.4], [8.3, 50.4], [8.3, 50.6], [8.2, 50.4]]]]]]], \JSON_THROW_ON_ERROR), ['http_code' => 200]);
        }), new NullLogger(), 'test-key');
        self::getContainer()->set(OpenRouteServiceIsochroneClient::class, $client);
        self::getContainer()->set(OpenRouteServiceGeocodeClient::class, new OpenRouteServiceGeocodeClient(new MockHttpClient(static fn (): never => throw new \LogicException('The coordinates are given; nothing is geocoded.')), new NullLogger(), 'test-key'));

        $tester = $this->tester();
        $exitCode = $tester->execute([
            '--name' => 'Kreisklinik Online',
            '--tier' => 'basic',
            '--beds' => 180,
            '--latitude' => 50.5,
            '--longitude' => 8.25,
            '--annual-volume' => 365,
            '--months' => 6,
            '--closure-share' => 0,
            '--apply' => true,
        ], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
        self::assertSame(1, $requests);
        self::assertMatchesRegularExpression('/✔ Location\s+completed\s+coordinates and isochrones fetched online/u', $tester->getDisplay());
        self::assertTrue($this->isochrones()->existsForHospital($this->createdHospital('Kreisklinik Online')));
    }

    /**
     * The command's own checks. The checks of the request itself (months, closure share, beds, coordinates) are
     * covered by {@see \App\Tests\DataFixtures\Unit\Generator\Application\Demo\NewDemoHospitalTest}.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('wrongAnswers')]
    public function testWrongAnswersAreRefusedBeforeAnythingIsWritten(array $options, int $exitCode, string $message): void
    {
        $users = $this->countRows('"user"');
        $hospitals = $this->countRows('hospital');
        $tester = $this->tester();

        self::assertSame($exitCode, $tester->execute($options, ['interactive' => false]));

        self::assertStringContainsString($message, $this->display($tester));
        self::assertSame([$users, $hospitals], [$this->countRows('"user"'), $this->countRows('hospital')]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int, string}>
     */
    public static function wrongAnswers(): iterable
    {
        $newHospital = ['--name' => 'X', '--tier' => 'basic', '--beds' => 100, '--annual-volume' => 365, '--months' => 6, '--closure-share' => 0.05];

        yield 'neither a new nor an existing hospital' => [['--annual-volume' => 365], Command::INVALID, 'Pass --name for a new hospital or --hospital for an existing one.'];
        yield 'an unknown tier' => [['--tier' => 'maximal'] + $newHospital, Command::INVALID, '--tier takes basic, extended or full.'];
        yield 'a public id instead of the hospital ID' => [['--hospital' => '0199a1b2-0000-7000-8000-000000000000', '--annual-volume' => 365], Command::INVALID, '--hospital expects the ID of a hospital, not "0199a1b2-0000-7000-8000-000000000000".'];
        yield 'an unknown hospital ID' => [['--hospital' => '999999', '--annual-volume' => 365], Command::INVALID, 'No hospital found with ID 999999.'];
        yield 'a dispatch area by name' => [$newHospital + ['--dispatch-area' => 'Leitstelle Nord'], Command::INVALID, '--dispatch-area expects the ID of a dispatch area, not "Leitstelle Nord".'];
        yield 'an unknown prepared location' => [$newHospital + ['--location' => 'nowhere', '--apply' => true], Command::FAILURE, 'Unknown prepared location "nowhere"'];
    }

    private function tester(): CommandTester
    {
        return new CommandTester(new Application(self::$kernel)->find('app:demo:hospital:create'));
    }

    /**
     * The display on one line: the console wraps messages at a width that depends on their content.
     */
    private function display(CommandTester $tester): string
    {
        return (string) preg_replace('/\s+/', ' ', str_replace('!', ' ', $tester->getDisplay()));
    }

    /**
     * Finds a hospital the wizard created and removes its isochrone file after the test.
     */
    private function createdHospital(string $name): Hospital
    {
        $hospital = $this->entityManager()->getRepository(Hospital::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Hospital::class, $hospital);
        $isochrones = $this->isochrones();
        if ($isochrones instanceof HospitalIsochroneFileStore && null !== ($path = $isochrones->pathFor($hospital))) {
            $this->files[] = $path;
        }

        return $hospital;
    }

    private function isochrones(): HospitalIsochroneStoreInterface
    {
        /** @var HospitalIsochroneStoreInterface $isochrones */
        $isochrones = self::getContainer()->get(HospitalIsochroneStoreInterface::class);

        return $isochrones;
    }

    /**
     * @return array<string, mixed>
     */
    private function masterData(int $id): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT h.public_id, h.name, h.tier, h.size, h.beds, h.location, h.latitude, h.longitude, h.address_street, h.address_city, h.dispatch_area_id, h.state_id, u.username AS owner
             FROM hospital h JOIN "user" u ON u.id = h.owner_id WHERE h.id = :id',
            ['id' => $id],
        );
        self::assertIsArray($row);

        return $row;
    }

    private function countRows(string $table): int
    {
        return (int) $this->connection()->fetchOne(\sprintf('SELECT COUNT(*) FROM %s', $table));
    }

    private function entityManager(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        return $entityManager;
    }
}
