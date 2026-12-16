<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Adapter;

use App\Import\Infrastructure\Adapter\SplCsvRowReader;
use App\Import\Infrastructure\Adapter\SplCsvStreamFactory;
use App\Import\Infrastructure\Charset\EncodingDetector;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Path;

/**
 * The same header in UTF-8, UTF-8 with BOM, ISO-8859-1 and CP850, read with encoding detection.
 */
final class SplCsvRowReaderAllEncodingsTest extends TestCase
{
    private TestHandler $logHandler;

    protected function setUp(): void
    {
        $this->logHandler = new TestHandler();
    }

    #[DataProvider('provideFixtures')]
    public function testHeaderIsNormalizedForEveryEncoding(string $file): void
    {
        $reader = $this->createReader($file);

        self::assertSame(
            ['strasse', 'strasse_2', 'khs_versorgungsgebiet_bezirk', 'aerztlich_begleitet'],
            $reader->header(),
        );
    }

    #[DataProvider('provideFixtureLogs')]
    public function testOpeningLogsOnlyTheUsedConversion(string $file, string $expectedLog): void
    {
        $this->createReader($file);

        self::assertSame(
            [['INFO', $expectedLog]],
            array_map(static fn (LogRecord $record): array => [$record->level->getName(), $record->message], $this->logHandler->getRecords()),
        );
    }

    #[DataProvider('provideFixtures')]
    public function testRowsAreKeyedByTheNormalizedHeader(string $file): void
    {
        $reader = $this->createReader($file);

        $rows = iterator_to_array($reader->rowsAssoc(), false);

        self::assertSame('ja', $rows[0]['aerztlich_begleitet']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideFixtures(): iterable
    {
        yield 'UTF-8' => ['utf8.csv'];
        yield 'UTF-8 with BOM' => ['utf8_bom.csv'];
        yield 'ISO-8859-1' => ['iso8859_1.csv'];
        yield 'CP850' => ['cp850.csv'];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideFixtureLogs(): iterable
    {
        yield 'UTF-8' => ['utf8.csv', 'CSV opened as UTF-8 (no conversion).'];
        yield 'UTF-8 with BOM' => ['utf8_bom.csv', 'CSV opened as UTF-8 (no conversion).'];
        yield 'ISO-8859-1' => ['iso8859_1.csv', 'CSV opened with iconv filter (ISO-8859-1 → UTF-8).'];
        yield 'CP850' => ['cp850.csv', 'CSV opened with iconv filter (CP850 → UTF-8).'];
    }

    private function createReader(string $file): SplCsvRowReader
    {
        return new SplCsvRowReader(
            new \SplFileObject(Path::join(\dirname(__DIR__, 3), 'Fixtures/csv', $file), 'r'),
            new EncodingDetector(),
            new SplCsvStreamFactory(new Logger('test', [$this->logHandler])),
            'auto',
            ';',
            '"',
        );
    }
}
