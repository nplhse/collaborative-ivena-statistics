<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Adapter;

use App\Import\Infrastructure\Adapter\SplCsvStreamFactory;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Path;

/**
 * The fixtures hold the same header in UTF-8, UTF-8 with BOM, ISO-8859-1 and CP850. The source
 * encodings are the ones EncodingDetector detects for them (see EncodingDetectorTest).
 */
final class SplCsvStreamFactoryTest extends TestCase
{
    private TestHandler $logHandler;
    private SplCsvStreamFactory $factory;

    protected function setUp(): void
    {
        $this->logHandler = new TestHandler();
        $this->factory = new SplCsvStreamFactory(new Logger('test', [$this->logHandler]));
    }

    #[DataProvider('provideEncodings')]
    public function testOpensEveryFixtureAsUtf8WithoutBom(string $file, string $sourceEncoding): void
    {
        $stream = $this->factory->openUtf8($this->fixture($file), $sourceEncoding, ';', '"', '');

        self::assertSame(
            ['Straße', 'Straße', 'KHS-Versorgungsgebiet/Bezirk?', 'Ärztlich-Begleitet'],
            $stream->fgetcsv(separator: ';', enclosure: '"', escape: ''),
        );
    }

    #[DataProvider('provideEncodingLogs')]
    public function testLogsOnlyTheUsedConversion(string $file, string $sourceEncoding, string $expectedLog): void
    {
        $this->factory->openUtf8($this->fixture($file), $sourceEncoding, ';', '"', '');

        self::assertSame(
            [['INFO', $expectedLog]],
            array_map(static fn (LogRecord $record): array => [$record->level->getName(), $record->message], $this->logHandler->getRecords()),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideEncodings(): iterable
    {
        yield 'UTF-8' => ['utf8.csv', 'UTF-8'];
        yield 'UTF-8 with BOM' => ['utf8_bom.csv', 'UTF-8'];
        yield 'ISO-8859-1' => ['iso8859_1.csv', 'ISO-8859-1'];
        yield 'CP850' => ['cp850.csv', 'CP850'];
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideEncodingLogs(): iterable
    {
        yield 'UTF-8' => ['utf8.csv', 'UTF-8', 'CSV opened as UTF-8 (no conversion).'];
        yield 'UTF-8 with BOM' => ['utf8_bom.csv', 'UTF-8', 'CSV opened as UTF-8 (no conversion).'];
        yield 'ISO-8859-1' => ['iso8859_1.csv', 'ISO-8859-1', 'CSV opened with iconv filter (ISO-8859-1 → UTF-8).'];
        yield 'CP850' => ['cp850.csv', 'CP850', 'CSV opened with iconv filter (CP850 → UTF-8).'];
    }

    private function fixture(string $file): string
    {
        return Path::join(\dirname(__DIR__, 3), 'Fixtures/csv', $file);
    }
}
