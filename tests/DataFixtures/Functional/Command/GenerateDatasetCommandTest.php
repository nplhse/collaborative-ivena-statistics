<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Functional\Command;

use App\DataFixtures\Generator\Application\Dataset\DatasetGenerator;
use App\DataFixtures\Generator\Application\Dataset\DatasetPeriod;
use App\DataFixtures\Generator\Application\Dataset\DatasetRequest;
use App\DataFixtures\Generator\Application\ProfileSelection;
use App\DataFixtures\Generator\Application\Run\GenerationRunScope;
use App\Tests\DataFixtures\Support\FailingDatasetProgress;
use App\Tests\DataFixtures\Support\GeneratedDataQueries;
use App\Tests\Support\DataFixtures\LoadsFixtureGroups;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The command `app:generate:dataset` (#877) on the participating hospitals of the synthetic catalog, which have no
 * data yet. The engine behind it is tested in
 * {@see \App\Tests\DataFixtures\Integration\Generator\Application\Dataset\DatasetGeneratorTest}.
 */
#[ResetDatabase]
#[ShareSetUpBeforeClassChanges]
final class GenerateDatasetCommandTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use GeneratedDataQueries;
    use LoadsFixtureGroups;

    private const string NOW = '2026-10-01 10:00:00';

    /** Stands in the data providers for a participating hospital without data. */
    private const string READY = 'ready';

    /** Stands in the data providers for a hospital that does not take part. */
    private const string OUTSIDE = 'outside';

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
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('wrongOptions')]
    public function testWrongOptionsAreRefused(array $options, string $message): void
    {
        $tester = $this->tester();

        self::assertSame(Command::INVALID, $tester->execute($this->withHospitals($options)));

        self::assertStringContainsString($message, $this->display($tester));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function wrongOptions(): iterable
    {
        yield 'no scope' => [[], 'Choose the scope'];
        yield 'two scopes' => [['--hospital' => [self::READY], '--all-participating' => true], 'Choose the scope'];
        yield 'profile options for two hospitals' => [['--hospital' => [self::READY, self::OUTSIDE], '--annual-volume' => 1000], '--annual-volume, --closure-share and --configuration take exactly one --hospital'];
        yield 'a public id instead of the hospital ID' => [['--hospital' => ['0199a1b2-0000-7000-8000-000000000000']], '--hospital expects the ID of a hospital, not "0199a1b2-0000-7000-8000-000000000000".'];
        yield 'an unknown hospital ID' => [['--hospital' => ['999999']], 'No hospital found with ID 999999.'];
    }

    public function testABlockedHospitalStopsTheRun(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute($this->withHospitals(['--hospital' => [self::READY, self::OUTSIDE], '--from' => '2026-06', '--to' => '2026-07'])));

        self::assertStringContainsString('does not take part', $tester->getDisplay());
    }

    public function testADryRunSkipsBlockedHospitalsAndWritesNothing(): void
    {
        $tester = $this->tester();

        $exitCode = $tester->execute($this->withHospitals(['--hospital' => [self::READY, self::OUTSIDE], '--from' => '2026-06', '--to' => '2026-07', '--skip-blocked' => true]));

        self::assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
        self::assertStringContainsString('Skipping 1 blocked hospital', $tester->getDisplay());
        self::assertStringContainsString('2026-06 – 2026-07 (2)', $tester->getDisplay());
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM import'));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM generation_run'));
        self::assertStringContainsString('Re-run with --apply to generate.', $this->display($tester));
    }

    public function testFromWithoutToRunsThroughTheMonthBeforeLast(): void
    {
        [$hospital] = $this->hospitalsWithoutData(1);
        $tester = $this->tester();

        // NOW is in October 2026: the period ends with August, the month before last.
        self::assertSame(Command::SUCCESS, $tester->execute(['--hospital' => [(string) $hospital], '--from' => '2026-07']), $tester->getDisplay());

        self::assertStringContainsString('2026-07 – 2026-08 (2)', $tester->getDisplay());
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM import'));
    }

    public function testARunGeneratesTheChosenMonths(): void
    {
        [$hospital] = $this->hospitalsWithoutData(1);
        $tester = $this->tester();

        $exitCode = $tester->execute(['--hospital' => [(string) $hospital], '--from' => '2026-07', '--to' => '2026-07', '--annual-volume' => 365, '--apply' => true]);

        self::assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
        self::assertStringContainsString('completed', $tester->getDisplay());
        self::assertSame(1, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM import WHERE hospital_id = :id AND file_path LIKE 'synthetic/allocations/%'", ['id' => $hospital]));
    }

    public function testARetryGeneratesTheFailedHospitalsAgainWithoutDuplicates(): void
    {
        [$hospital] = $this->hospitalsWithoutData(1);
        $runId = $this->failedRun($hospital);
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute(['--retry' => $runId, '--apply' => true]), $tester->getDisplay());

        $retry = $this->connection()->fetchAssociative("SELECT status, settings->>'retry_of' AS retry_of, settings->>'existing' AS existing, settings->'selections' AS selections FROM generation_run WHERE id <> :run", ['run' => $runId]);
        self::assertIsArray($retry);
        self::assertSame(['completed', $runId, 'fill', '{"'.$hospital.'": {"annual_volume": 365}}'], [$retry['status'], $retry['retry_of'], $retry['existing'], $retry['selections']]);
        self::assertSame(2, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM import WHERE hospital_id = :id AND file_path LIKE 'synthetic/allocations/%'", ['id' => $hospital]));
        self::assertSame($this->rows('allocation', $hospital), (int) $this->connection()->fetchOne("SELECT SUM(row_count) FROM import WHERE hospital_id = :id AND file_path LIKE 'synthetic/allocations/%'", ['id' => $hospital]), 'no duplicates');
    }

    public function testTheFailedHospitalsOfARunAreRetriedOnce(): void
    {
        [$hospital] = $this->hospitalsWithoutData(1);
        $runId = $this->failedRun($hospital);
        $datasets = $this->datasets();
        $datasets->generate($datasets->start($datasets->prepare($datasets->retryRequest($runId))));
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['--retry' => $runId, '--apply' => true]));

        self::assertStringContainsString('nothing to generate', $this->display($tester), 'the second retry finds the hospital complete');
    }

    /**
     * A run of June and July 2026 whose only hospital failed after its first month and was rolled back.
     */
    private function failedRun(int $hospital): string
    {
        $datasets = $this->datasets();
        $plan = $datasets->prepare(new DatasetRequest(GenerationRunScope::One, [$hospital], DatasetPeriod::between('2026-06', '2026-07'), selections: [$hospital => new ProfileSelection(annualVolume: 365)]));
        $runId = $datasets->start($plan);
        self::assertTrue($datasets->generate($runId, new FailingDatasetProgress())->hasFailures());

        return $runId;
    }

    /**
     * Replaces the placeholders of the data providers by the IDs of real hospitals.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function withHospitals(array $options): array
    {
        if (!\is_array($options['--hospital'] ?? null)) {
            return $options;
        }
        [$ready] = $this->hospitalsWithoutData(1);
        $outside = (int) $this->connection()->fetchOne('SELECT id FROM hospital WHERE NOT is_participating ORDER BY id LIMIT 1');
        $ids = [self::READY => (string) $ready, self::OUTSIDE => (string) $outside];
        $options['--hospital'] = array_map(static fn (mixed $key): string => $ids[$key] ?? (string) $key, $options['--hospital']);

        return $options;
    }

    /**
     * The display on one line: the console wraps messages at a width that depends on their content.
     */
    private function display(CommandTester $tester): string
    {
        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    private function tester(): CommandTester
    {
        return new CommandTester(new Application(self::$kernel)->find('app:generate:dataset'));
    }

    private function datasets(): DatasetGenerator
    {
        /** @var DatasetGenerator $datasets */
        $datasets = self::getContainer()->get(DatasetGenerator::class);

        return $datasets;
    }
}
