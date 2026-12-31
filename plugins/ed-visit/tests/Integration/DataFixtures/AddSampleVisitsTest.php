<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\DataFixtures;

use App\Allocation\Domain\Entity\Hospital;
use App\DataFixtures\FixtureVolumeResolver;
use App\DataFixtures\SampleData\Application\Event\SampleDataGenerated;
use App\Encounter\Domain\Entity\EncounterAccessGrant;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Tests\Support\DataFixtures\LoadsFixtureGroups;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use Cois\Plugin\EdVisit\DataFixtures\AddSampleVisits;
use Cois\Plugin\EdVisit\DataFixtures\Application\GeneratedEncounters;
use Cois\Plugin\EdVisit\DataFixtures\Application\SyntheticVisit;
use Cois\Plugin\EdVisit\DataFixtures\Infrastructure\SyntheticEncounterLoader;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The sample visits (ADR 061) on the synthetic allocations of the test preset, with one hospital of each size and two
 * months: every hospital gets one encounter import per month, built from its allocations and matched with them; `foo`
 * gets the pilot role and an encounter grant for its hospital; the files command writes the same visits.
 */
#[ResetDatabase]
#[ShareSetUpBeforeClassChanges]
final class AddSampleVisitsTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use LoadsFixtureGroups;

    private const string UNTIL = '2026-09-30';

    /** The day after {@see self::UNTIL}: the generated period ends yesterday. */
    private const string NOW = '2026-10-01 10:00:00';

    /** Holds the files of the files command; removed after each test. */
    private string $directory = '';

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::mockTime(new \DateTimeImmutable(self::NOW));
        self::loadFixtureGroupsForTheClass(['allocations']);
        self::bootKernel();
        self::addSampleVisits();
        self::ensureKernelShutdown();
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
        if ('' !== $this->directory) {
            new Filesystem()->remove($this->directory);
        }
        parent::tearDown();
    }

    public function testOneHospitalOfEachSizeGetsOneImportForEachMonth(): void
    {
        self::assertSame(
            ['Large|2026-08', 'Large|2026-09', 'Medium|2026-08', 'Medium|2026-09', 'Small|2026-08', 'Small|2026-09'],
            $this->connection()->fetchFirstColumn("SELECT h.size || '|' || substring(i.file_path from '([0-9-]+)[.]csv$') FROM import i JOIN encounter_import ei ON ei.import_id = i.id JOIN hospital h ON h.id = i.hospital_id ORDER BY 1"),
        );
    }

    /**
     * @param list<string> $others sizes of the hospitals after the one of `foo`
     */
    #[DataProvider('profiles')]
    public function testASmallProfileCoversFewerHospitalsStartingWithTheOneOfFoo(string $profile, array $others): void
    {
        self::addSampleVisits($profile, $output = new BufferedOutput());

        $names = $this->connection()->fetchAllKeyValue('SELECT size, name FROM hospital WHERE id IN (SELECT hospital_id FROM encounter)');
        self::assertSame(
            [(string) $this->hospital()->getName(), ...array_map(static fn (string $size): string => (string) $names[$size], $others)],
            array_map(static fn (string $line): string => (string) preg_replace('/^ED visits of (.+): .*$/', '$1', $line), explode("\n", trim($output->fetch()))),
        );
    }

    /**
     * The hospital of `foo` is the medium one of the test preset.
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function profiles(): iterable
    {
        yield 'smallest' => ['minimal', []];
        yield 'default of the development' => ['medium', ['Small']];
        yield 'demo' => ['large', ['Small', 'Large']];
    }

    public function testOnlyTheLastTwelveMonthsOfALongerPeriodGetVisits(): void
    {
        self::addSampleVisits('minimal', firstDay: '2025-08-01');

        $months = $this->connection()->fetchFirstColumn("SELECT substring(i.file_path from '([0-9-]+)[.]csv$') FROM import i JOIN encounter_import ei ON ei.import_id = i.id WHERE i.hospital_id = ? ORDER BY 1", [$this->hospital()->getId()]);
        self::assertCount(12, $months);
        self::assertSame('2025-10', $months[0]);
        self::assertSame('2026-09', $months[11]);
    }

    public function testTheHospitalOfFooIsOneOfThem(): void
    {
        self::assertContains((int) $this->hospital()->getId(), array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT DISTINCT hospital_id FROM encounter')));
    }

    public function testTheVisitsOfEveryHospitalAndMonthAreMatched(): void
    {
        self::assertSame(6, (int) $this->connection()->fetchOne("SELECT COUNT(DISTINCT v.import_id) FROM encounter_match m JOIN ed_visit v ON v.encounter_id = m.encounter_id WHERE m.status = 'auto_accepted'"));
    }

    /**
     * The interrupted run wrote one month less and stopped before the matcher.
     */
    public function testAnotherRunCompletesAnInterruptedOneWithoutDuplicates(): void
    {
        $visits = $this->storedVisits();
        $matches = $this->storedMatches();

        self::addSampleVisits();
        self::assertSame($visits, $this->storedVisits());
        self::assertSame($matches, $this->storedMatches());

        $import = $this->importOf('2026-09');
        $this->connection()->executeStatement('DELETE FROM encounter_match WHERE hospital_id = ?', [$this->hospital()->getId()]);
        $this->connection()->executeStatement('UPDATE encounter SET allocation_id = NULL, allocation_assigned_at = NULL WHERE hospital_id = ?', [$this->hospital()->getId()]);
        $this->connection()->executeStatement('WITH visits AS (DELETE FROM ed_visit WHERE import_id = ? RETURNING encounter_id) DELETE FROM encounter WHERE id IN (SELECT encounter_id FROM visits)', [$import['id']]);
        $this->connection()->executeStatement('DELETE FROM import WHERE id = ?', [$import['id']]);
        self::assertLessThan(\count($visits), \count($this->storedVisits()));

        self::addSampleVisits();
        self::assertSame($visits, $this->storedVisits());
        self::assertSame($matches, $this->storedMatches());
        $grants = $this->entityManager()->getRepository(EncounterAccessGrant::class)->findBy(['user' => $this->user('foo')]);
        self::assertCount(1, $grants);
    }

    public function testFooOwnsTheDemoHospital(): void
    {
        self::assertSame((int) $this->user('foo')->getId(), (int) $this->hospital()->getOwner()?->getId());
    }

    public function testFooGetsThePilotRole(): void
    {
        self::assertContains(UserRole::ENCOUNTER_BETA, $this->user('foo')->getRoles());
    }

    public function testFooGetsOneEncounterGrantForTheDemoHospital(): void
    {
        $grants = $this->entityManager()->getRepository(EncounterAccessGrant::class)->findBy(['user' => $this->user('foo')]);

        self::assertCount(1, $grants);
        self::assertSame((int) $this->hospital()->getId(), (int) $grants[0]->getHospital()->getId());
        self::assertSame([EncounterGrantAction::Upload, EncounterGrantAction::Review, EncounterGrantAction::ViewCases], $grants[0]->getActions());
    }

    public function testTheAdminInheritsThePilotRoleInsteadOfGettingIt(): void
    {
        self::assertNotContains(UserRole::ENCOUNTER_BETA, $this->user('admin')->getRoles());
    }

    /**
     * 85 % of the allocations of the month get a linked visit.
     */
    #[DataProvider('months')]
    public function testTheVisitsOfAMonthAreBuiltFromItsAllocations(string $month): void
    {
        $allocations = (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM allocation WHERE hospital_id = ? AND arrival_at >= ? AND arrival_at < ?',
            [$this->hospital()->getId(), $month.'-01', new \DateTimeImmutable($month.'-01')->modify('+1 month')->format('Y-m-d')],
        );

        self::assertGreaterThan(0, $allocations);
        self::assertSame((int) round($allocations * 0.85), $this->regenerate($month)->countsByKind()['linked']);
    }

    /**
     * Same seed, same visits: the loader generates exactly what is stored.
     */
    #[DataProvider('months')]
    public function testTheLoaderGeneratesTheStoredVisits(string $month): void
    {
        $generated = $this->regenerate($month);
        $import = $this->importOf($month);

        self::assertSame(\count($generated->visits), (int) $import['inserted']);
        self::assertSame(
            array_map(static fn (SyntheticVisit $visit): string => $visit->matchingAnchor()->format('Y-m-d H:i').'|'.$visit->cells['age'].'|'.$visit->cells['gender'], $generated->visits),
            $this->connection()->fetchFirstColumn(
                "SELECT to_char(COALESCE(v.ed_admission_at, v.first_assessment_contact_at), 'YYYY-MM-DD HH24:MI') || '|' || e.age || '|' || e.gender FROM encounter e JOIN ed_visit v ON v.encounter_id = e.id WHERE v.import_id = ? ORDER BY COALESCE(v.ed_admission_at, v.first_assessment_contact_at), e.id",
                [$import['id']],
            ),
        );
    }

    public function testTheFilesCommandWritesKeyExportsAndTruthOfTheStoredVisits(): void
    {
        $this->directory = sys_get_temp_dir().'/encounter-files-'.bin2hex(random_bytes(4));

        $tester = $this->filesCommand();
        $exitCode = $tester->execute(['--hospital' => (string) $this->hospital()->getId(), '--month' => '2026-09', '--output-dir' => $this->directory]);

        self::assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
        self::assertFileExists($this->directory.'/encounter-key.json');
        self::assertFileExists($this->directory.'/ed_visit_synthetic_2026-09_part1.csv');
        self::assertFileExists($this->directory.'/ed_visit_synthetic_2026-09_part2.csv');
        /** @var array{visits: list<array<string, mixed>>} $truth */
        $truth = json_decode((string) file_get_contents($this->directory.'/truth.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertCount((int) $this->importOf('2026-09')['inserted'], $truth['visits']);
    }

    public function testTheFilesCommandRefusesAMonthAfterThePeriod(): void
    {
        $this->directory = sys_get_temp_dir().'/encounter-files-'.bin2hex(random_bytes(4));

        self::assertSame(Command::INVALID, $this->filesCommand()->execute(['--hospital' => (string) $this->hospital()->getId(), '--month' => '2026-10', '--output-dir' => $this->directory]));
    }

    public function testTheFilesCommandExpectsAnExistingHospitalId(): void
    {
        $tester = $this->filesCommand();

        self::assertSame(Command::INVALID, $tester->execute(['--hospital' => (string) $this->hospital()->getPublicId(), '--month' => '2026-09']));
        self::assertStringContainsString('Pass --hospital=<id> of an existing hospital', $tester->getDisplay());
        self::assertSame(Command::INVALID, $tester->execute(['--hospital' => '999999', '--month' => '2026-09']));
        self::assertStringContainsString('No hospital found with ID 999999.', $tester->getDisplay());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function months(): iterable
    {
        yield 'August' => ['2026-08'];
        yield 'September' => ['2026-09'];
    }

    private static function addSampleVisits(string $profile = 'large', OutputInterface $output = new NullOutput(), string $firstDay = '2026-08-01'): void
    {
        $listener = self::getContainer()->get(AddSampleVisits::class);
        self::assertInstanceOf(AddSampleVisits::class, $listener);
        /** @var list<int> $hospitalIds */
        $hospitalIds = self::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT DISTINCT hospital_id FROM allocation ORDER BY hospital_id');
        $seed = self::getContainer()->get(FixtureVolumeResolver::class)->resolve()->seed;

        $listener(new SampleDataGenerated($hospitalIds, new \DateTimeImmutable($firstDay), new \DateTimeImmutable(self::UNTIL), $profile, $seed, $output));
    }

    /**
     * @return list<string>
     */
    private function storedVisits(): array
    {
        /** @var list<string> $visits */
        $visits = $this->connection()->fetchFirstColumn("SELECT hospital_id || '|' || visit_fingerprint FROM ed_visit ORDER BY 1");

        return $visits;
    }

    /**
     * @return list<string>
     */
    private function storedMatches(): array
    {
        /** @var list<string> $matches */
        $matches = $this->connection()->fetchFirstColumn("SELECT m.allocation_id || '|' || v.visit_fingerprint || '|' || m.status FROM encounter_match m JOIN ed_visit v ON v.encounter_id = m.encounter_id ORDER BY 1");

        return $matches;
    }

    private function regenerate(string $month): GeneratedEncounters
    {
        $loader = self::getContainer()->get(SyntheticEncounterLoader::class);
        self::assertInstanceOf(SyntheticEncounterLoader::class, $loader);

        return $loader->generate($this->hospital(), $this->seed(), $month, new \DateTimeImmutable(self::UNTIL));
    }

    /**
     * @return array<string, mixed>
     */
    private function importOf(string $month): array
    {
        $import = $this->connection()->fetchAssociative('SELECT i.id, ei.inserted FROM import i JOIN encounter_import ei ON ei.import_id = i.id WHERE i.hospital_id = ? AND i.file_path LIKE ?', [$this->hospital()->getId(), '%/'.$month.'.csv']);
        self::assertIsArray($import);

        return $import;
    }

    private function filesCommand(): CommandTester
    {
        return new CommandTester(new Application(self::$kernel)->find('app:generate:encounter-files'));
    }

    private function hospital(): Hospital
    {
        $hospitalId = (int) $this->connection()->fetchOne("SELECT h.id FROM hospital h JOIN \"user\" u ON u.id = h.owner_id WHERE u.username = 'foo'");
        $hospital = $this->entityManager()->find(Hospital::class, $hospitalId);
        self::assertInstanceOf(Hospital::class, $hospital);

        return $hospital;
    }

    private function user(string $username): User
    {
        $user = $this->entityManager()->getRepository(User::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function seed(): int
    {
        return $this->resolver()->resolve()->seed;
    }

    private function resolver(): FixtureVolumeResolver
    {
        $resolver = self::getContainer()->get(FixtureVolumeResolver::class);
        self::assertInstanceOf(FixtureVolumeResolver::class, $resolver);

        return $resolver;
    }

    private function entityManager(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        return $entityManager;
    }

    private function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        return $connection;
    }
}
