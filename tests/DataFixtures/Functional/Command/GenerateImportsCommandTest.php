<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Functional\Command;

use App\DataFixtures\Generator\Application\HospitalMonthGenerator;
use App\DataFixtures\Generator\Application\HospitalProfileResolver;
use App\DataFixtures\Generator\Application\SyntheticImportMarker;
use App\Tests\DataFixtures\Support\GeneratedDataQueries;
use App\Tests\Support\DataFixtures\LoadsFixtureGroups;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The command `app:generate:imports` (ADR 022) adds one month for a hospital. The refusals need only the
 * participating hospitals; the month added to a full load of the test preset `minimal` (`allocations`) shows that
 * it runs through the pipeline.
 */
#[ResetDatabase]
#[ShareSetUpBeforeClassChanges]
final class GenerateImportsCommandTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use GeneratedDataQueries;
    use LoadsFixtureGroups;

    /** The generated period ends yesterday, on {@see self::LAST_DAY}. */
    private const string NOW = '2026-10-01 10:00:00';

    private const string LAST_DAY = '2026-09-30';

    private const string MONTH = '2026-08';

    /** Holds the pattern package of a test; removed after it. */
    private string $directory = '';

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::mockTime(new \DateTimeImmutable(self::NOW));
        self::loadFixtureGroupsForTheClass(['participation']);
    }

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime(new \DateTimeImmutable(self::NOW));
        self::bootKernel();
        $this->directory = sys_get_temp_dir().'/pattern-month-'.bin2hex(random_bytes(4));
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }

    public function testAMonthWithDataIsRefusedAndTheTableShowsTheHospitalsStructure(): void
    {
        [$hospital] = $this->hospitalsWithoutData(1);
        /** @var HospitalMonthGenerator $generator */
        $generator = self::getContainer()->get(HospitalMonthGenerator::class);
        $generator->generate($this->volume(), $this->hospital($hospital), self::MONTH, new \DateTimeImmutable(self::LAST_DAY));
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['--hospital' => [(string) $hospital], '--month' => self::MONTH, '--apply' => true]));

        self::assertStringContainsString('already has allocations', $tester->getDisplay());
        /** @var HospitalProfileResolver $profiles */
        $profiles = self::getContainer()->get(HospitalProfileResolver::class);
        self::assertStringContainsString($profiles->resolve($this->hospital($hospital), $this->volume()->seed)->configuration, $tester->getDisplay());
    }

    public function testAMonthAfterTheLastDayIsRefused(): void
    {
        [$hospital] = $this->hospitalsWithoutData(1);
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['--hospital' => [(string) $hospital], '--month' => '2026-10', '--apply' => true]));

        self::assertStringContainsString('lies after the last day', $tester->getDisplay());
    }

    public function testAnUnknownHospitalWritesNothing(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['--hospital' => ['999999'], '--month' => self::MONTH, '--apply' => true]));

        self::assertStringContainsString('unknown hospital', $tester->getDisplay());
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM import'));
    }

    public function testAPublicIdInsteadOfTheHospitalIdIsRefused(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::INVALID, $tester->execute(['--hospital' => ['00000000-0000-0000-0000-000000000000'], '--month' => self::MONTH, '--apply' => true]));

        self::assertStringContainsString('--hospital expects the ID of a hospital', $tester->getDisplay());
    }

    public function testWithoutApplyOnlyThePlannedCountsAreShown(): void
    {
        [$hospital] = $this->hospitalsWithoutData(1);
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute(['--hospital' => [(string) $hospital], '--month' => self::MONTH]), $tester->getDisplay());

        self::assertStringContainsString('planned', $tester->getDisplay());
        self::assertStringContainsString('Re-run with --apply to generate.', $tester->getDisplay());
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM import'));
    }

    /**
     * An invalid pattern package stops before the first row (#883).
     */
    public function testAnInvalidPatternPackageWritesNothing(): void
    {
        [$hospital] = $this->hospitalsWithoutData(1);
        new Filesystem()->dumpFile($this->directory.'/broken.json', '{"meta": {"format": "ivena-distribution-patterns", "version": 1}}');
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['--hospital' => [(string) $hospital], '--month' => self::MONTH, '--patterns' => $this->directory.'/broken.json', '--apply' => true]));

        self::assertStringContainsString('is not a valid pattern package', $tester->getDisplay());
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM import'));
    }

    /**
     * A month freed in a full load is generated again and runs through the pipeline: projection, closure analysis
     * and the KPIs of its upload days.
     */
    public function testAFreeMonthRunsThroughThePipeline(): void
    {
        self::loadFixtureGroups(['allocations']);
        $publicId = (string) $this->connection()->fetchOne('SELECT h.public_id FROM import i JOIN hospital h ON h.id = i.hospital_id WHERE i.file_path LIKE \'synthetic/allocations/%\' ORDER BY i.file_path LIMIT 1');
        $hospitalId = (int) $this->connection()->fetchOne('SELECT id FROM hospital WHERE public_id = :id', ['id' => $publicId]);
        $this->assertKpisMatchTheUploads('after the full load');
        $this->deleteImport($this->importId(SyntheticImportMarker::ALLOCATIONS, $publicId, self::MONTH));
        $this->deleteImport($this->importId(SyntheticImportMarker::CLOSURES, $publicId, self::MONTH));
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute(['--hospital' => [(string) $hospitalId], '--month' => self::MONTH, '--apply' => true]), $tester->getDisplay());

        $importId = $this->importId(SyntheticImportMarker::ALLOCATIONS, $publicId, self::MONTH);
        self::assertGreaterThan(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM allocation_stats_projection WHERE import_id = :id', ['id' => $importId]));
        self::assertGreaterThan(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM closure_event e JOIN hospital h ON h.id = e.hospital_id WHERE h.public_id = :id', ['id' => $publicId]));
        $uploadDay = (string) $this->connection()->fetchOne('SELECT CAST(created_at AS date) FROM import WHERE id = :id', ['id' => $importId]);
        self::assertGreaterThan(self::MONTH.'-31', $uploadDay, 'uploaded after the month');
        self::assertLessThanOrEqual(self::LAST_DAY, $uploadDay, 'not after the last day of the period');
        $this->assertKpisMatchTheUploads('after a month added later');
    }

    private function tester(): CommandTester
    {
        return new CommandTester(new Application(self::$kernel)->find('app:generate:imports'));
    }
}
