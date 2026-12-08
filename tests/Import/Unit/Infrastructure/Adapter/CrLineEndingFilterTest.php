<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Adapter;

use App\Import\Infrastructure\Adapter\CrLineEndingFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * #2338: lone CRs become LF, CRLF stays, a CR at the end of a chunk waits for the next one.
 */
final class CrLineEndingFilterTest extends TestCase
{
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

    /**
     * @param array{0: string, 1: string} $expected
     */
    #[DataProvider('chunks')]
    public function testConvertsOneChunk(string $text, bool $final, array $expected): void
    {
        self::assertSame($expected, CrLineEndingFilter::convert($text, $final));
    }

    /**
     * @return iterable<string, array{string, bool, array{0: string, 1: string}}>
     */
    public static function chunks(): iterable
    {
        yield 'lone CRs' => ["a;b\rc;d\r\"x\ry\"", false, ["a;b\nc;d\n\"x\ny\"", '']];
        yield 'CRLF and LF stay' => ["a\r\nb\nc", false, ["a\r\nb\nc", '']];
        yield 'trailing CR is held back' => ["a\rb\r", false, ["a\nb", "\r"]];
        yield 'trailing CR of the last chunk is converted' => ["a\rb\r", true, ["a\nb\n", '']];
        yield 'empty chunk' => ['', false, ['', '']];
    }

    public function testACrlfSplitAtTheBucketBoundaryStaysOneLineBreak(): void
    {
        // PHP reads a stream in chunks of 8192 bytes: the CR is the last byte of the first chunk, its LF the first of
        // the second.
        $first = str_repeat('a', 8191)."\r";
        $path = $this->write($first."\nb\rc\r");

        self::assertSame([str_repeat('a', 8191)."\r\n", "b\n", "c\n"], $this->lines($path));
    }

    public function testALoneCrAtTheBucketBoundaryIsOneLineBreak(): void
    {
        $path = $this->write(str_repeat('a', 8191)."\rb\r");

        self::assertSame([str_repeat('a', 8191)."\n", "b\n"], $this->lines($path));
    }

    public function testRegisteringTwiceIsHarmless(): void
    {
        CrLineEndingFilter::register();
        CrLineEndingFilter::register();

        self::assertContains(CrLineEndingFilter::NAME, stream_get_filters());
    }

    /**
     * @return list<string>
     */
    private function lines(string $path): array
    {
        CrLineEndingFilter::register();
        $file = new \SplFileObject(\sprintf('php://filter/read=%s/resource=%s', CrLineEndingFilter::NAME, $path), 'r');
        $lines = [];
        while (!$file->eof()) {
            $line = $file->fgets();
            if ('' !== $line) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    private function write(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cr_filter_');
        self::assertNotFalse($path);
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;

        return $path;
    }
}
