<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Adapter;

use App\Import\Application\Contracts\RejectWriterInterface;
use App\Import\Domain\Entity\Import;
use App\Import\Infrastructure\Adapter\SplCsvRejectWriter;
use App\Tests\Import\Contract\RejectWriterContract;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

final class SplCsvRejectWriterContractTest extends TestCase
{
    use RejectWriterContract;

    private string $rejectsBaseDir;

    private SplCsvRejectWriter $writer;

    private Import $import;

    #[\Override]
    protected function setUp(): void
    {
        $this->rejectsBaseDir = sys_get_temp_dir().'/'.uniqid('reject-writer-contract-', true);
        $this->writer = new SplCsvRejectWriter(new Filesystem(), $this->rejectsBaseDir, new MockClock('2026-03-15 10:00:00'));
        $this->import = new Import();
        new \ReflectionProperty(Import::class, 'id')->setValue($this->import, 42);
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->rejectsBaseDir);

        parent::tearDown();
    }

    #[\Override]
    protected function writer(): RejectWriterInterface
    {
        return $this->writer;
    }

    #[\Override]
    protected function import(): Import
    {
        return $this->import;
    }

    /**
     * Reads the file back with the writer's CSV controls; messages are joined with " | ", the row is JSON.
     */
    #[\Override]
    protected function writtenRejects(): array
    {
        $file = new \SplFileObject((string) $this->writer->getPath());
        $file->setFlags(\SplFileObject::READ_CSV | \SplFileObject::SKIP_EMPTY | \SplFileObject::READ_AHEAD);
        $file->setCsvControl(';', "\0", '\\');

        $rejects = [];
        foreach ($file as $index => $record) {
            if (0 === $index || !\is_array($record)) {
                continue;
            }

            [$line, $messages, $row] = array_map(strval(...), $record);
            $rejects[] = [
                'line' => '' === $line ? null : (int) $line,
                'messages' => explode(' | ', $messages),
                'row' => (array) json_decode($row, true, flags: JSON_THROW_ON_ERROR),
            ];
        }

        return $rejects;
    }
}
