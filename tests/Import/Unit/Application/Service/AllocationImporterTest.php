<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Service;

use App\Import\Application\Contracts\AllocationPersisterInterface;
use App\Import\Application\Contracts\AllocationRowProcessorInterface;
use App\Import\Application\Contracts\RejectWriterInterface;
use App\Import\Application\Contracts\RowTypeDetectorInterface;
use App\Import\Application\Exception\ImportRunSupersededException;
use App\Import\Application\Exception\RowRejectException;
use App\Import\Application\Service\AllocationImporter;
use App\Import\Application\Service\AllocationRowProcessorRegistry;
use App\Import\Application\ShortName\ShortNameRowCheck;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\AllocationRowType;
use App\Tests\Import\Doubles\InMemoryRejectWriter;
use App\Tests\Import\Doubles\InMemoryRowReader;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\ErrorHandler\BufferingLogger;

final class AllocationImporterTest extends TestCase
{
    private function createNoopProcessor(AllocationRowType $type): AllocationRowProcessorInterface
    {
        return new readonly class($type) implements AllocationRowProcessorInterface {
            public function __construct(private AllocationRowType $type)
            {
            }

            public function type(): AllocationRowType
            {
                return $this->type;
            }

            public function warm(): void
            {
            }

            public function process(array $row, Import $import, int $lineNo): void
            {
            }
        };
    }

    private function createThrowingProcessor(AllocationRowType $type, \Throwable $exception): AllocationRowProcessorInterface
    {
        return new readonly class($type, $exception) implements AllocationRowProcessorInterface {
            public function __construct(
                private AllocationRowType $type,
                private \Throwable $exception,
            ) {
            }

            public function type(): AllocationRowType
            {
                return $this->type;
            }

            public function warm(): void
            {
            }

            public function process(array $row, Import $import, int $lineNo): void
            {
                throw $this->exception;
            }
        };
    }

    public function testUnknownRowTypeIsRejectedAndSummarized(): void
    {
        $reader = InMemoryRowReader::fromAssocRows([
            ['foo' => 'bar'],
        ]);
        $rejectWriter = new InMemoryRejectWriter();

        $detector = $this->createStub(RowTypeDetectorInterface::class);
        $detector->method('detect')->willReturn(null);

        $persister = $this->createStub(AllocationPersisterInterface::class);

        $registry = new AllocationRowProcessorRegistry([]);

        $logger = new BufferingLogger();

        $importer = new AllocationImporter($reader, $detector, $registry, $persister, $rejectWriter, $logger, new ShortNameRowCheck(1, []));

        $summary = $importer->import(new Import());

        self::assertSame(1, $summary->total);
        self::assertSame(0, $summary->ok);
        self::assertSame(1, $summary->rejected);

        $records = $rejectWriter->all();
        self::assertCount(1, $records);
        self::assertSame(['Unable to detect a supported row type.'], $records[0]['messages']);
        self::assertSame(
            [['reject.row_type_unknown', ['line' => 2, 'messages' => ['Unable to detect a supported row type.']]]],
            $this->warnings($logger),
        );
    }

    public function testRowRejectExceptionFromProcessorIsWrittenAndSummarized(): void
    {
        $reader = InMemoryRowReader::fromAssocRows([
            ['pzc' => 'A1', 'age' => 'not-a-number'],
        ]);
        $rejectWriter = new InMemoryRejectWriter();

        $detector = $this->createStub(RowTypeDetectorInterface::class);
        $detector->method('detect')->willReturn(AllocationRowType::ALLOCATION);

        $persister = $this->createStub(AllocationPersisterInterface::class);

        $processor = $this->createThrowingProcessor(
            AllocationRowType::ALLOCATION,
            new RowRejectException(['age: invalid']),
        );
        $registry = new AllocationRowProcessorRegistry([$processor]);

        $logger = new BufferingLogger();

        $importer = new AllocationImporter($reader, $detector, $registry, $persister, $rejectWriter, $logger, new ShortNameRowCheck(1, []));

        $summary = $importer->import(new Import());

        self::assertSame(1, $summary->total);
        self::assertSame(0, $summary->ok);
        self::assertSame(1, $summary->rejected);

        $records = $rejectWriter->all();
        self::assertCount(1, $records);
        self::assertSame(['age: invalid'], $records[0]['messages']);
        self::assertSame(
            [['reject.row_rejected', ['line' => 2, 'messages' => ['age: invalid']]]],
            $this->warnings($logger),
        );
    }

    public function testOkAndRejectedRowsAreCountedAndPersisterFlushesOnce(): void
    {
        $reader = InMemoryRowReader::fromAssocRows([
            ['pzc' => 'A1'],
            ['pzc' => 'B2'],
        ]);
        $rejectWriter = new InMemoryRejectWriter();

        $detector = $this->createStub(RowTypeDetectorInterface::class);
        $detector->method('detect')->willReturnOnConsecutiveCalls(AllocationRowType::ALLOCATION, null);

        $persister = $this->createMock(AllocationPersisterInterface::class);
        $persister->expects($this->once())->method('clear');
        $persister->expects($this->once())->method('flush');

        $processor = $this->createNoopProcessor(AllocationRowType::ALLOCATION);
        $registry = new AllocationRowProcessorRegistry([$processor]);

        $logger = $this->createStub(LoggerInterface::class);

        $importer = new AllocationImporter($reader, $detector, $registry, $persister, $rejectWriter, $logger, new ShortNameRowCheck(1, []));

        $summary = $importer->import(new Import());

        self::assertSame(2, $summary->total);
        self::assertSame(1, $summary->ok);
        self::assertSame(1, $summary->rejected);
    }

    public function testUnexpectedExceptionFromProcessorIsRethrownAndRejectWriterIsClosed(): void
    {
        $reader = InMemoryRowReader::fromAssocRows([
            ['pzc' => 'A1'],
        ]);

        $closed = false;
        $rejectWriter = $this->createStub(RejectWriterInterface::class);
        $rejectWriter->method('close')->willReturnCallback(static function () use (&$closed): void {
            $closed = true;
        });

        $detector = $this->createStub(RowTypeDetectorInterface::class);
        $detector->method('detect')->willReturn(AllocationRowType::ALLOCATION);

        $persister = $this->createStub(AllocationPersisterInterface::class);

        $processor = $this->createThrowingProcessor(
            AllocationRowType::ALLOCATION,
            new \RuntimeException('boom'),
        );
        $registry = new AllocationRowProcessorRegistry([$processor]);

        $logger = $this->createStub(LoggerInterface::class);

        $importer = new AllocationImporter($reader, $detector, $registry, $persister, $rejectWriter, $logger, new ShortNameRowCheck(1, []));

        $error = $this->importCatchingError($importer);

        self::assertInstanceOf(\RuntimeException::class, $error);
        self::assertSame('boom', $error->getMessage());
        self::assertTrue($closed);
    }

    public function testSupersededRunDropsThePendingChunkAndRethrows(): void
    {
        $reader = InMemoryRowReader::fromAssocRows([['foo' => 'bar']]);
        $detector = $this->createStub(RowTypeDetectorInterface::class);
        $detector->method('detect')->willReturn(AllocationRowType::ALLOCATION);
        $registry = new AllocationRowProcessorRegistry([$this->createNoopProcessor(AllocationRowType::ALLOCATION)]);
        $superseded = new ImportRunSupersededException(1, 'run');

        $persister = $this->createMock(AllocationPersisterInterface::class);
        $persister->method('flush')->willThrowException($superseded);
        $persister->expects($this->exactly(2))->method('clear');

        $rejectWriter = $this->createMock(RejectWriterInterface::class);
        $rejectWriter->expects($this->once())->method('close')->willThrowException($superseded);

        $importer = new AllocationImporter($reader, $detector, $registry, $persister, $rejectWriter, $this->createStub(LoggerInterface::class), new ShortNameRowCheck(1, []));

        $this->expectExceptionObject($superseded);

        $importer->import(new Import());
    }

    public function testFailingRejectWriterCloseDoesNotHideTheOriginalError(): void
    {
        $reader = InMemoryRowReader::fromAssocRows([['foo' => 'bar']]);
        $detector = $this->createStub(RowTypeDetectorInterface::class);
        $detector->method('detect')->willReturn(AllocationRowType::ALLOCATION);
        $registry = new AllocationRowProcessorRegistry([
            $this->createThrowingProcessor(AllocationRowType::ALLOCATION, new \RuntimeException('deadlock')),
        ]);

        $rejectWriter = $this->createStub(RejectWriterInterface::class);
        $rejectWriter->method('close')->willThrowException(new \LogicException('entity manager closed'));

        $logger = $this->createStub(LoggerInterface::class);
        $logged = [];
        $logger->method('critical')->willReturnCallback(static function (string $message) use (&$logged): void {
            $logged[] = $message;
        });

        $importer = new AllocationImporter($reader, $detector, $registry, $this->createStub(AllocationPersisterInterface::class), $rejectWriter, $logger, new ShortNameRowCheck(1, []));

        $error = $this->importCatchingError($importer);

        self::assertInstanceOf(\RuntimeException::class, $error);
        self::assertSame('deadlock', $error->getMessage());
        self::assertContains('import.abort.reject_close_failed', $logged);
    }

    /**
     * Runs the import and returns the error it rethrows, so the test can assert on it and on
     * what happened before it was rethrown.
     */
    private function importCatchingError(AllocationImporter $importer): ?\Throwable
    {
        try {
            $importer->import(new Import());
        } catch (\Throwable $error) {
            return $error;
        }

        return null;
    }

    public function testRowsOfOtherHospitalsAreSkippedCountedAndLoggedWithoutNames(): void
    {
        // Klinikum Nord (1): two own rows, two rows of Kreiskrankenhaus Süd (2), one row with an unknown name.
        $reader = InMemoryRowReader::fromAssocRows([
            ['krankenhaus_kurzname' => 'Klinikum Nord', 'line' => 'a'],
            ['krankenhaus_kurzname' => 'KKH Süd', 'line' => 'b'],
            ['krankenhaus_kurzname' => 'Praxis Ost', 'line' => 'c'],
            ['krankenhaus_kurzname' => 'KKH Süd', 'line' => 'd'],
            ['krankenhaus_kurzname' => 'Klinikum Nord', 'line' => 'e'],
        ]);
        $detector = $this->createStub(RowTypeDetectorInterface::class);
        $detector->method('detect')->willReturn(AllocationRowType::ALLOCATION);
        $processed = new \ArrayObject();
        $processor = new readonly class($processed) implements AllocationRowProcessorInterface {
            /** @param \ArrayObject<int, string> $processed */
            public function __construct(private \ArrayObject $processed)
            {
            }

            public function type(): AllocationRowType
            {
                return AllocationRowType::ALLOCATION;
            }

            public function warm(): void
            {
            }

            public function process(array $row, Import $import, int $lineNo): void
            {
                $this->processed[] = $lineNo.':'.(string) $row['line'];
            }
        };
        $logger = new BufferingLogger();
        $importer = new AllocationImporter(
            $reader,
            $detector,
            new AllocationRowProcessorRegistry([$processor]),
            $this->createStub(AllocationPersisterInterface::class),
            new InMemoryRejectWriter(),
            $logger,
            new ShortNameRowCheck(1, ['klinikum nord' => 1, 'kkh süd' => 2]),
        );

        $summary = $importer->import(new Import());

        // Line numbers stay those of the file, the header is line 1.
        self::assertSame(['2:a', '4:c', '6:e'], $processed->getArrayCopy());
        self::assertSame(3, $summary->total);
        self::assertSame(3, $summary->ok);
        self::assertSame(0, $summary->rejected);
        self::assertSame([2 => 2], $summary->shortNameReport?->otherHospitalRows);
        self::assertSame(['Praxis Ost' => 1], $summary->shortNameReport->unknownNameRows);
        self::assertSame([['import.other_hospital_rows', [
            'id' => null,
            'type' => null,
            'hospital_id' => null,
            'other_hospitals' => '2:2',
            'other_hospital_records' => 2,
            'unknown_names' => 1,
            'unknown_name_records' => 1,
        ]]], $this->warnings($logger));
    }

    /**
     * @return list<array{string, array<string, mixed>}>
     */
    private function warnings(BufferingLogger $logger): array
    {
        $warnings = array_filter($logger->cleanLogs(), static fn (array $log): bool => 'warning' === $log[0]);

        return array_values(array_map(static fn (array $log): array => [$log[1], $log[2]], $warnings));
    }
}
