<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Adapter;

use App\Import\Application\Contracts\RowReaderInterface;
use App\Import\Infrastructure\Adapter\SplCsvRowReader;
use App\Import\Infrastructure\Adapter\SplCsvStreamFactory;
use App\Import\Infrastructure\Charset\EncodingDetector;
use App\Tests\Import\Contract\RowReaderContract;
use Psr\Log\NullLogger;

final class SplCsvRowReaderContractTest extends RowReaderContract
{
    /** @var list<string> */
    private array $files = [];

    #[\Override]
    protected function tearDown(): void
    {
        array_map(unlink(...), $this->files);

        parent::tearDown();
    }

    /**
     * Writes an IVENA-style file: UTF-8, semicolons, every cell quoted.
     */
    #[\Override]
    protected function reader(array $rawHeader, array $rows): RowReaderInterface
    {
        $path = tempnam(sys_get_temp_dir(), 'row-reader-contract-');
        self::assertNotFalse($path);
        $this->files[] = $path;

        $lines = array_map(
            static fn (array $cells): string => implode(';', array_map(static fn (string $cell): string => '"'.str_replace('"', '""', $cell).'"', $cells)),
            [$rawHeader, ...$rows],
        );
        file_put_contents($path, implode("\n", $lines)."\n");

        return new SplCsvRowReader(new \SplFileObject($path, 'r'), new EncodingDetector(), new SplCsvStreamFactory(new NullLogger()), 'UTF-8');
    }
}
