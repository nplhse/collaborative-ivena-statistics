<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Infrastructure\Export;

use App\Research\Infrastructure\Export\TarArchiveWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The fallback archive for servers without `phar` (#2652). Archives are read back with PharData, so the test checks
 * that a standard reader understands them.
 */
#[CoversClass(TarArchiveWriter::class)]
final class TarArchiveWriterTest extends TestCase
{
    private string $directory;

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/tar-writer-test-'.bin2hex(random_bytes(8));
        new Filesystem()->mkdir($this->directory);
        file_put_contents($this->directory.'/source.csv', "a,b\n");
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testAPlainArchiveHasOneHeaderAndOnePaddedBlockPerEntryAndTwoEndBlocks(): void
    {
        $archive = $this->directory.'/out.tar';

        new TarArchiveWriter()->write($archive, ['export/data.csv' => $this->directory.'/source.csv'], ['export/README.txt' => 'hello'], new \DateTimeImmutable('2026-12-16 12:00:00 UTC'), false);

        // 2 entries × (512 header + 512 content) + 1024 end = 3072 bytes
        self::assertSame(3072, filesize($archive));
        $tar = new \PharData($archive);
        self::assertSame("a,b\n", $tar['export/data.csv']->getContent());
        self::assertSame('hello', $tar['export/README.txt']->getContent());
        self::assertSame(1797422400, $tar['export/README.txt']->getMTime());
    }

    public function testACompressedArchiveIsGzipAndReadsTheSame(): void
    {
        $archive = $this->directory.'/out.tar.gz';

        new TarArchiveWriter()->write($archive, ['export/data.csv' => $this->directory.'/source.csv'], [], new \DateTimeImmutable('2026-12-16 12:00:00 UTC'), true);

        self::assertSame("\x1f\x8b", (string) file_get_contents($archive, length: 2));
        self::assertSame("a,b\n", new \PharData($archive)['export/data.csv']->getContent());
    }

    public function testANameOverOneHundredBytesIsSplitIntoPrefixAndName(): void
    {
        $archive = $this->directory.'/out.tar';
        $folder = str_repeat('f', 80);
        $name = $folder.'/'.str_repeat('n', 60).'.csv';

        new TarArchiveWriter()->write($archive, [], [$name => 'x'], new \DateTimeImmutable('2026-12-16 12:00:00 UTC'), false);

        self::assertSame('x', new \PharData($archive)[$name]->getContent());
    }

    public function testANameThatDoesNotFitIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('is too long for a tar archive');

        new TarArchiveWriter()->write($this->directory.'/out.tar', [], [str_repeat('n', 120) => 'x'], new \DateTimeImmutable('2026-12-16 12:00:00 UTC'), false);
    }
}
