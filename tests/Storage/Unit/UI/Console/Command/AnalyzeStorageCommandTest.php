<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\UI\Console\Command;

use App\Storage\Application\Measurement\StorageMeasurementRecorder;
use App\Storage\Domain\Entity\StorageMeasurement;
use App\Storage\UI\Console\Command\AnalyzeStorageCommand;
use App\Tests\Support\Storage\InMemoryStorageMeasurementRepository;
use App\Tests\Support\Storage\StorageMeasurementBuilder;
use App\Tests\Support\Storage\StubStorageAnalyzer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * Options, exit codes and output of `app:storage:analyze` on a stubbed analyzer: 2500 bytes vendor, 500 bytes imports
 * and a 1000-byte database (see StubStorageAnalyzer). The measurement itself is in StorageAnalyzerTest, storing and
 * announcing in StorageMeasurementRecorderTest; the functional AnalyzeStorageCommandTest runs the wired command.
 */
#[CoversClass(AnalyzeStorageCommand::class)]
final class AnalyzeStorageCommandTest extends TestCase
{
    private InMemoryStorageMeasurementRepository $repository;

    private LockFactory $lockFactory;

    #[\Override]
    protected function setUp(): void
    {
        $this->repository = new InMemoryStorageMeasurementRepository();
        $this->lockFactory = new LockFactory(new InMemoryStore());
    }

    /**
     * @return iterable<string, array{array<string, bool|string>, string}>
     */
    public static function invalidOptions(): iterable
    {
        yield 'unknown format' => [['--format' => 'xml'], 'Unknown format "xml"; use table or json.'];
        yield '--no-notify without --persist' => [['--no-notify' => true], '--no-notify only applies together with --persist.'];
    }

    /**
     * @param array<string, bool|string> $options
     */
    #[DataProvider('invalidOptions')]
    public function testRejectsInvalidOptionsBeforeMeasuring(array $options, string $message): void
    {
        $tester = $this->tester();

        $status = $tester->execute($options);

        self::assertSame(Command::INVALID, $status);
        self::assertStringContainsString($message, $this->display($tester));
        self::assertNull($this->repository->latest());
    }

    public function testShowsTheShareOfEveryCategory(): void
    {
        $tester = $this->tester();

        $tester->execute([]);

        $display = $this->display($tester);
        self::assertStringContainsString('database 1000 B 25.0 %', $display);
        self::assertStringContainsString('imports 500 B 12.5 %', $display);
        self::assertStringContainsString('application 2.4 KB 62.5 %', $display);
    }

    public function testShowsTheCapacity(): void
    {
        $tester = $this->tester();

        $tester->execute([]);

        $display = $this->display($tester);
        self::assertStringContainsString('Used (files + database) 3.9 KB', $display);
        self::assertStringContainsString('Reference budget (4.9 KB)', $display);
        self::assertStringContainsString('Level notice', $display);
        self::assertStringContainsString('Filesystem 29.3 KB free of 97.7 KB', $display);
    }

    public function testSaysWhenTheFilesystemSpaceIsUnknown(): void
    {
        $tester = $this->tester(filesystem: false);

        $tester->execute([]);

        self::assertStringContainsString('Filesystem unknown', $this->display($tester));
    }

    /**
     * @return iterable<string, array{int, bool}>
     */
    public static function verbosities(): iterable
    {
        yield 'normal' => [OutputInterface::VERBOSITY_NORMAL, false];
        yield 'verbose' => [OutputInterface::VERBOSITY_VERBOSE, true];
    }

    #[DataProvider('verbosities')]
    public function testListsTheContributorsOnlyWhenVerbose(int $verbosity, bool $listed): void
    {
        $tester = $this->tester();

        $tester->execute([], ['verbosity' => $verbosity]);

        self::assertSame($listed, str_contains($this->display($tester), 'project imports var_imports 500 B measured'));
    }

    public function testFailsAndNamesThePartsThatCouldNotBeMeasured(): void
    {
        $tester = $this->tester(databaseFails: true);

        $status = $tester->execute([]);

        self::assertSame(Command::FAILURE, $status);
        $display = $this->display($tester);
        self::assertStringContainsString('[WARNING] 1 part(s) could not be measured: database: connection refused', $display);
        self::assertStringContainsString('Used (files + database) unknown', $display);
        self::assertStringContainsString('imports 500 B -', $display, 'no share without a total');
    }

    public function testADryRunStoresNothing(): void
    {
        $tester = $this->tester();

        $tester->execute([]);

        self::assertStringContainsString('Dry run: nothing was stored.', $this->display($tester));
        self::assertNull($this->repository->latest());
    }

    /**
     * @return iterable<string, array{array<string, bool>, list<StorageMeasurement>, string}>
     */
    public static function persistedRuns(): iterable
    {
        yield 'first run, notified' => [
            ['--persist' => true],
            [],
            'Stored as the measurement of 2026-10-26. Storage alerts and the daily report were triggered.',
        ];
        yield 'second run, not notified' => [
            ['--persist' => true, '--no-notify' => true],
            [StorageMeasurementBuilder::create(day: StubStorageAnalyzer::MEASURED_ON)],
            'Stored as the measurement of 2026-10-26, replacing the earlier run of that day. Storage alerts and the daily report were not triggered (--no-notify).',
        ];
    }

    /**
     * @param array<string, bool>      $options
     * @param list<StorageMeasurement> $earlierRuns
     */
    #[DataProvider('persistedRuns')]
    public function testSaysWhatWasStored(array $options, array $earlierRuns, string $note): void
    {
        $this->repository = new InMemoryStorageMeasurementRepository(...$earlierRuns);
        $tester = $this->tester();

        $status = $tester->execute($options);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString($note, $this->display($tester));
    }

    public function testPrintsTheMeasurementAsJson(): void
    {
        $tester = $this->tester();

        $tester->execute(['--format' => 'json']);

        $payload = json_decode($tester->getDisplay(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame('/app', $payload['root']);
        self::assertSame('2026-10-25T23:30:00+00:00', $payload['measured_at']);
        self::assertSame(4000, $payload['used_bytes']);
        self::assertSame('notice', $payload['level']);
        self::assertSame(['database', 'imports', 'media', 'application', 'temporary', 'other'], array_column($payload['categories'], 'key'));
        self::assertSame([1000, 500, 0, 2500, 0, 0], array_column($payload['categories'], 'bytes'));
        self::assertSame(['vendor', 'var_imports', 'database'], array_column($payload['items'], 'contributor'));
        self::assertSame([], $payload['failures']);
        self::assertNull($payload['stored'], 'a dry run');
    }

    public function testReportsTheStoredDayInJson(): void
    {
        $tester = $this->tester();

        $tester->execute(['--persist' => true, '--format' => 'json']);

        $payload = json_decode($tester->getDisplay(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame(['measured_on' => '2026-10-26', 'replaced_earlier_run' => false, 'announced' => true], $payload['stored']);
    }

    public function testPersistFailsWhileAnotherMeasurementRuns(): void
    {
        $lock = $this->lockFactory->createLock('storage-measurement');
        $lock->acquire();
        $tester = $this->tester();

        $status = $tester->execute(['--persist' => true]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('Another storage measurement is running; try again when it has finished.', $this->display($tester));
        self::assertNull($this->repository->latest());
    }

    /**
     * The display on one line, without the table padding and the margins of wrapped boxes.
     */
    private function display(CommandTester $tester): string
    {
        return (string) preg_replace('/\s*\n\s*!?\s*|\s{2,}/', ' ', $tester->getDisplay());
    }

    private function tester(bool $databaseFails = false, bool $filesystem = true): CommandTester
    {
        $analyzer = StubStorageAnalyzer::create(databaseFails: $databaseFails, filesystem: $filesystem);
        $recorder = new StorageMeasurementRecorder($analyzer, $this->repository, new EventDispatcher(), $this->lockFactory);

        return new CommandTester(new AnalyzeStorageCommand($analyzer, $recorder));
    }
}
