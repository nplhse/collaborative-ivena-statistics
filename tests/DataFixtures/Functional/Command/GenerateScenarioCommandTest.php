<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Functional\Command;

use App\DataFixtures\Generator\Application\Scenario\ScenarioCatalog;
use App\DataFixtures\Generator\Application\Scenario\ScenarioGenerator;
use App\Tests\DataFixtures\Support\GeneratedDataQueries;
use App\Tests\Support\DataFixtures\LoadsFixtureGroups;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The command `app:generate:scenario` (ADR 022) over the data of the test preset `minimal`: a heat scenario on
 * 2026-07-20 and an icy road on 2026-01-14 for the hospital with the most allocations.
 */
#[ResetDatabase]
#[ShareSetUpBeforeClassChanges]
final class GenerateScenarioCommandTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use GeneratedDataQueries;
    use LoadsFixtureGroups;

    /** The generated period ends yesterday, on 2026-09-30. */
    private const string NOW = '2026-10-01 10:00:00';

    private const string LAST_DAY = '2026-09-30';

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::mockTime(new \DateTimeImmutable(self::NOW));
        self::loadFixtureGroupsForTheClass(['allocations']);
    }

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime(new \DateTimeImmutable(self::NOW));
        self::bootKernel();
    }

    public function testRemovingAScenarioRestoresAllocationsProjectionAndKpis(): void
    {
        $before = $this->snapshot();
        $this->apply('heat', '2026-07-20');
        self::assertNotEquals($before, $this->snapshot(), 'heat adds rows');
        $tester = $this->tester();
        $applied = $this->snapshot();

        self::assertSame(Command::SUCCESS, $tester->execute(['scenario' => 'heat', '--at' => '2026-07-20', '--remove' => true]), $tester->getDisplay());
        self::assertStringContainsString('Dry run: nothing was deleted.', $tester->getDisplay());
        self::assertEquals($applied, $this->snapshot(), 'without --apply the removal is only shown');

        self::assertSame(Command::SUCCESS, $tester->execute(['scenario' => 'heat', '--at' => '2026-07-20', '--remove' => true, '--apply' => true]), $tester->getDisplay());

        self::assertEquals($before, $this->snapshot());
    }

    public function testRemovingFailsWhenNothingIsLeftToRemove(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['scenario' => 'heat', '--at' => '2026-07-20', '--remove' => true, '--apply' => true]));
    }

    public function testASecondApplicationIsRefused(): void
    {
        $this->apply('icy-road', '2026-01-14');
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['scenario' => 'icy-road', '--hospital' => [(string) $this->activeHospital()], '--at' => '2026-01-14', '--apply' => true]));

        self::assertStringContainsString('already has the scenario', $tester->getDisplay());
    }

    public function testADryRunWritesNothing(): void
    {
        $before = $this->snapshot();
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute(['scenario' => 'heat', '--hospital' => [(string) $this->activeHospital()], '--at' => '2026-07-20']), $tester->getDisplay());

        self::assertStringContainsString('Re-run with --apply to apply the scenario.', $tester->getDisplay());
        self::assertEquals($before, $this->snapshot());
    }

    public function testADispatchAreaIsChosenByItsId(): void
    {
        $tester = $this->tester();
        $area = (int) $this->connection()->fetchOne('SELECT dispatch_area_id FROM hospital WHERE id = :id', ['id' => $this->activeHospital()]);

        self::assertSame(Command::SUCCESS, $tester->execute(['scenario' => 'heat', '--dispatch-area' => (string) $area, '--at' => '2026-07-20']), $tester->getDisplay());
        self::assertStringContainsString('Allocations', $tester->getDisplay());

        self::assertSame(Command::INVALID, $tester->execute(['scenario' => 'heat', '--dispatch-area' => 'Nord', '--at' => '2026-07-20']));
        self::assertStringContainsString('--dispatch-area expects the ID of a dispatch area, not "Nord".', $tester->getDisplay());
        self::assertSame(Command::INVALID, $tester->execute(['scenario' => 'heat', '--dispatch-area' => '999999', '--at' => '2026-07-20']));
        self::assertStringContainsString('No dispatch area found with ID 999999.', $tester->getDisplay());
    }

    private function apply(string $scenario, string $day): void
    {
        /** @var ScenarioGenerator $generator */
        $generator = self::getContainer()->get(ScenarioGenerator::class);
        $generator->apply(ScenarioCatalog::get($scenario), $this->volume(), [$this->hospital($this->activeHospital())], new \DateTimeImmutable($day), new \DateTimeImmutable(self::LAST_DAY), 'test');
    }

    private function activeHospital(): int
    {
        return (int) $this->connection()->fetchOne('SELECT hospital_id FROM allocation GROUP BY hospital_id ORDER BY COUNT(*) DESC LIMIT 1');
    }

    /**
     * Counts that a scenario changes and its removal must restore.
     *
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        return [
            'allocations' => (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM allocation'),
            'projection' => (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM allocation_stats_projection'),
            'imports' => (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM import'),
            'kpis' => $this->connection()->fetchAllAssociative('SELECT date, hospital_id, records_total FROM kpi_daily ORDER BY date, hospital_id NULLS FIRST'),
        ];
    }

    private function tester(): CommandTester
    {
        return new CommandTester(new Application(self::$kernel)->find('app:generate:scenario'));
    }
}
