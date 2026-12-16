<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Adapter;

use App\Import\Application\Structure\FileFormatProfileCollector;
use App\Import\Domain\ValueObject\ImportFileFormatProfile;
use App\Import\Infrastructure\Adapter\SplCsvRowReader;
use App\Import\Infrastructure\Adapter\SplCsvStreamFactory;
use App\Import\Infrastructure\Charset\EncodingDetector;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * #2338: a CSV file that ends its lines with CR only is read record by record, like the same file with LF or CRLF.
 */
final class SplCsvRowReaderCrLineEndingsTest extends TestCase
{
    private const string CSV = "Kurzname;Bemerkung;Typ\nKH Nord;\"erste Zeile\nzweite Zeile\";Klinik\nKH Süd;kurz;Klinik\n";

    private const array ROWS = [
        ['kurzname' => 'KH Nord', 'bemerkung' => "erste Zeile\nzweite Zeile", 'typ' => 'Klinik'],
        ['kurzname' => 'KH Süd', 'bemerkung' => 'kurz', 'typ' => 'Klinik'],
    ];

    /** @var list<string> */
    private array $tempFiles = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }
        $this->tempFiles = [];
    }

    #[DataProvider('variants')]
    public function testEveryLineEndingGivesTheSameRows(string $content): void
    {
        self::assertSame(self::ROWS, iterator_to_array($this->reader($this->write($content))->rowsAssoc(), false));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function variants(): iterable
    {
        yield 'LF' => [self::CSV];
        yield 'CRLF' => [str_replace("\n", "\r\n", self::CSV)];
        yield 'CR' => [str_replace("\n", "\r", self::CSV)];
        yield 'CR with byte order mark' => ["\xEF\xBB\xBF".str_replace("\n", "\r", self::CSV)];
        yield 'CR, ISO-8859-1' => [(string) iconv('UTF-8', 'ISO-8859-1', str_replace("\n", "\r", self::CSV))];
        yield 'CR, CP850' => [(string) iconv('UTF-8', 'CP850', str_replace("\n", "\r", self::CSV))];
        yield 'CR, last line without line break' => [rtrim(str_replace("\n", "\r", self::CSV), "\r")];
    }

    #[DataProvider('detection')]
    public function testDetectsCrLineEndingsFromTheFirstLineBreak(string $content, bool $expected): void
    {
        self::assertSame($expected, $this->factory()->usesCrLineEndings($this->write($content)));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function detection(): iterable
    {
        yield 'CR' => ["a;b\rc;d\r", true];
        yield 'CRLF' => ["a;b\r\nc;d\r\n", false];
        yield 'LF' => ["a;b\nc;d\n", false];
        yield 'LF first, CR later' => ["a;b\nc;d\re", false];
        yield 'no line break' => ['a;b', false];
        yield 'empty file' => ['', false];
        yield 'CR right before the probe ends, LF after it' => [str_repeat('a', 8191)."\r\n", false];
        yield 'no line break in the probe' => [str_repeat('a', 8192)."\r", false];
    }

    public function testAFileThatCannotBeReadIsNotTreatedAsACrFile(): void
    {
        self::assertFalse($this->factory()->usesCrLineEndings(sys_get_temp_dir().'/missing-'.bin2hex(random_bytes(4)).'.csv'));
    }

    public function testTheFormatProfileReportsCrForAConvertedFile(): void
    {
        $collector = new FileFormatProfileCollector();
        $reader = $this->reader($this->write(str_replace("\n", "\r", self::CSV)), $collector);
        iterator_to_array($reader->rows(), false);

        $profile = $collector->profile(3, 0, [], null);

        self::assertSame(ImportFileFormatProfile::LINE_ENDING_CR, $profile->lineEnding());
        self::assertSame(['crlf' => 0, 'lf' => 0, 'cr' => 3], $profile->recordEndings);
        self::assertSame([2, 1, 1], [$profile->records, $profile->lineBreaksInFields, $profile->multiLineRecords]);
    }

    public function testTheConversionIsLogged(): void
    {
        $handler = new TestHandler();
        $path = $this->write(str_replace("\n", "\r", self::CSV));

        new SplCsvRowReader(new \SplFileObject($path, 'r'), new EncodingDetector(), new SplCsvStreamFactory(new Logger('test', [$handler])));

        self::assertTrue($handler->hasInfoThatContains('CSV opened with CR line endings converted to LF.'));
    }

    private function reader(string $path, ?FileFormatProfileCollector $observer = null): SplCsvRowReader
    {
        return new SplCsvRowReader(new \SplFileObject($path, 'r'), new EncodingDetector(), $this->factory(), observer: $observer);
    }

    private function factory(): SplCsvStreamFactory
    {
        return new SplCsvStreamFactory(new Logger('test', [new TestHandler()]));
    }

    private function write(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cr_csv_');
        self::assertNotFalse($path);
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;

        return $path;
    }
}
