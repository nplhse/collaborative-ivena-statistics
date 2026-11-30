<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\MessageHandler;

use App\Import\Application\Message\PurgePendingImportUploadsMessage;
use App\Import\Application\MessageHandler\PurgePendingImportUploadsMessageHandler;
use App\Import\Application\Service\PendingImportUploadStore;
use App\Shared\Infrastructure\Monitoring\JobRun\CurrentJobRun;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

final class PurgePendingImportUploadsMessageHandlerTest extends TestCase
{
    private string $baseDir;
    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->baseDir = sys_get_temp_dir().'/pending-upload-purge-'.bin2hex(random_bytes(4));
        $this->filesystem = new Filesystem();
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->baseDir);
    }

    public function testTheJobRunRecordsHowManyFilesWereDeleted(): void
    {
        $clock = new MockClock('2026-11-20 12:00:00');
        $twentyFiveHoursAgo = $clock->now()->getTimestamp() - 25 * 3600;
        // One abandoned upload of two files, 25 hours old.
        $this->dumpPendingFile(str_repeat('a', 32).'.upload', $twentyFiveHoursAgo);
        $this->dumpPendingFile(str_repeat('a', 32).'.json', $twentyFiveHoursAgo);
        $jobRun = new CurrentJobRun();
        $jobRun->begin();
        $handler = new PurgePendingImportUploadsMessageHandler(new PendingImportUploadStore($this->baseDir, $this->filesystem, $clock), $jobRun);

        $handler(new PurgePendingImportUploadsMessage());

        self::assertSame(['deleted_files' => 2], $jobRun->metrics());
    }

    private function dumpPendingFile(string $name, int $modifiedAt): void
    {
        $path = $this->baseDir.'/pending/3/'.$name;
        $this->filesystem->dumpFile($path, 'x');
        touch($path, $modifiedAt);
    }
}
