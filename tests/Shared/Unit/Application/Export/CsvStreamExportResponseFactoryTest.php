<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Application\Export;

use App\Shared\Application\Export\CsvStreamExportResponseFactory;
use PHPUnit\Framework\TestCase;

final class CsvStreamExportResponseFactoryTest extends TestCase
{
    public function testTheExportIsNeitherCachedNorStored(): void
    {
        $response = new CsvStreamExportResponseFactory()->create('allocations.csv', static fn (): int => 0);

        // Pseudonymised allocation rows must not stay in a browser cache, e.g. on a shared workstation (#1814).
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame('attachment; filename=allocations.csv', $response->headers->get('Content-Disposition'));
    }

    public function testWriteRowWritesCsvLine(): void
    {
        $factory = new CsvStreamExportResponseFactory();
        $stream = fopen('php://temp', 'w+');
        self::assertIsResource($stream);

        $factory->writeRow($stream, ['id', 'name', null, 42]);
        rewind($stream);
        $line = stream_get_contents($stream) ?: '';
        fclose($stream);

        self::assertSame("id,name,,42\n", $line);
    }

    public function testWriteRowNeutralizesFormulaInjectionInStrings(): void
    {
        $factory = new CsvStreamExportResponseFactory();
        $stream = fopen('php://temp', 'w+');
        self::assertIsResource($stream);

        $factory->writeRow($stream, ['=1+1', -5, 3.5, 'safe']);
        rewind($stream);
        $line = stream_get_contents($stream) ?: '';
        fclose($stream);

        self::assertSame("'=1+1,-5,3.5,safe\n", $line);
    }
}
