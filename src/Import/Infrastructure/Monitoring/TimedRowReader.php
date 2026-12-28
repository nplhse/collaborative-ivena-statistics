<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Monitoring;

use App\Import\Application\Contracts\RowReaderInterface;
use App\Shared\Application\DateTime\DurationClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Adds the time spent advancing the inner reader (file I/O, CSV parsing, charset conversion) to the run's read phase.
 * Created per run by ImportRunTelemetry, never a service.
 */
#[Exclude]
final readonly class TimedRowReader implements RowReaderInterface
{
    public function __construct(
        private RowReaderInterface $inner,
        private ImportRunTelemetry $telemetry,
        private DurationClockInterface $durations,
    ) {
    }

    #[\Override]
    public function rows(): iterable
    {
        return $this->timed($this->inner->rows());
    }

    #[\Override]
    public function header(): ?array
    {
        $started = $this->durations->start();
        $header = $this->inner->header();
        $this->telemetry->addReadTime($this->durations->elapsedNanoseconds($started));

        return $header;
    }

    #[\Override]
    public function rowsAssoc(): iterable
    {
        return $this->timed($this->inner->rowsAssoc());
    }

    /**
     * @template T
     *
     * @param iterable<T> $rows
     *
     * @return \Generator<int, T>
     */
    private function timed(iterable $rows): \Generator
    {
        $started = $this->durations->start();
        $iterator = $rows instanceof \Iterator ? $rows : (static fn (): \Generator => yield from $rows)();
        $iterator->rewind();
        $this->telemetry->addReadTime($this->durations->elapsedNanoseconds($started));

        while ($iterator->valid()) {
            /** @var T $row valid() is true, so the iterator has a current element */
            $row = $iterator->current();
            yield $row;

            $started = $this->durations->start();
            $iterator->next();
            $this->telemetry->addReadTime($this->durations->elapsedNanoseconds($started));
        }
    }
}
