<?php

declare(strict_types=1);

namespace App\Import\Application\Factory;

use App\Import\Application\Contracts\CsvRecordObserverInterface;
use App\Import\Application\Contracts\RowReaderInterface;
use App\Import\Infrastructure\Adapter\SplCsvRowReader;
use App\Import\Infrastructure\Adapter\SplCsvStreamFactory;
use App\Import\Infrastructure\Charset\EncodingDetector;

final readonly class RowReaderFactory
{
    public function __construct(
        private EncodingDetector $encodingDetector,
        private SplCsvStreamFactory $streamFactory,
    ) {
    }

    /**
     * @param CsvRecordObserverInterface|null $observer sees the raw records while they are read (#1993)
     */
    public function createFromCsvFile(string $filePath, ?CsvRecordObserverInterface $observer = null): RowReaderInterface
    {
        return new SplCsvRowReader(
            new \SplFileObject($filePath, 'r'),
            $this->encodingDetector,
            $this->streamFactory,
            observer: $observer,
        );
    }
}
