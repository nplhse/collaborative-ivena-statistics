<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Charset;

use App\Import\Infrastructure\Charset\EncodingDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EncodingDetectorTest extends TestCase
{
    private string $fixtures;

    protected function setUp(): void
    {
        $this->fixtures = \dirname(__DIR__, 5).'/tests/Import/Fixtures/csv';
    }

    #[DataProvider('cases')]
    public function testDetect(string $file, string $expected): void
    {
        $detected = new EncodingDetector()->detectFromPath($this->fixtures.'/'.$file);

        self::assertSame($expected, $detected);
    }

    /**
     * @return list<array{0:string,1:string}>
     */
    public static function cases(): array
    {
        return [
            ['utf8.csv', 'UTF-8'],
            ['utf8_bom.csv', 'UTF-8'],
            ['iso8859_1.csv', 'ISO-8859-1'],
            ['cp850.csv', 'CP850'],
        ];
    }

    /**
     * Files that are not UTF-8: CP850 or ISO-8859-1 by which spells more German umlauts (#2653).
     */
    #[DataProvider('singleByteFiles')]
    public function testSingleByteEncodingFollowsTheUmlauts(string $bytes, string $expected): void
    {
        $path = tempnam(sys_get_temp_dir(), 'enc');
        self::assertIsString($path);
        file_put_contents($path, $bytes);

        try {
            self::assertSame($expected, new EncodingDetector()->detectFromPath($path));
        } finally {
            unlink($path);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function singleByteFiles(): iterable
    {
        // "Sekundäranlass;Ansteckungsfähig;Krankenhaus-Kurzname" / "Rüsselsheim" with ä = 0x84, ü = 0x81.
        yield 'IVENA header in CP850' => ["Sekund\x84ranlass;Ansteckungsf\x84hig;Krankenhaus-Kurzname\nX;nein;GPR R\x81sselsheim\n", 'CP850'];
        yield 'IVENA header in ISO-8859-1' => ["Sekund\xE4ranlass;Ansteckungsf\xE4hig\nX;nein\n", 'ISO-8859-1'];
        // Windows-1252 quotes (0x84, 0x93) lie in the CP850 range, but the umlauts win.
        yield 'Windows-1252 quotes and umlauts' => ["Bemerkung\n\x84Gr\xFCn\x93 f\xFCr \xC4rzte\n", 'ISO-8859-1'];
        yield 'no umlaut at all' => ["Preis\n12 \xB0C\n", 'ISO-8859-1'];
    }
}
