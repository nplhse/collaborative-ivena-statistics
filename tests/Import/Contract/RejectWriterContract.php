<?php

declare(strict_types=1);

namespace App\Tests\Import\Contract;

use App\Import\Application\Contracts\RejectWriterInterface;
use App\Import\Domain\Entity\Import;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Expectations every RejectWriterInterface meets: start() begins a run with a count of 0, every write() is counted,
 * and after close() each reject can be read back with its line, messages and row, in write order.
 */
abstract class RejectWriterContract extends KernelTestCase
{
    public function testTheCountIsZeroAfterStart(): void
    {
        $writer = $this->writer();

        $writer->start($this->import());

        self::assertSame(0, $writer->getCount());
    }

    public function testEveryWriteIsCounted(): void
    {
        $writer = $this->writer();
        $writer->start($this->import());

        $writer->write(['age' => 'x'], ['age: invalid'], 2);
        $writer->write(['age' => 'y'], ['age: invalid'], 3);

        self::assertSame(2, $writer->getCount());
    }

    public function testStartResetsTheCount(): void
    {
        $writer = $this->writer();
        $import = $this->import();
        $writer->start($import);
        $writer->write(['age' => 'x'], ['age: invalid'], 2);

        $writer->start($import);

        self::assertSame(0, $writer->getCount());
    }

    public function testARejectKeepsItsLineMessagesAndRow(): void
    {
        $writer = $this->writer();
        $writer->start($this->import());

        $writer->write(['age' => 'not a number', 'pzc' => 'A1'], ['age: invalid', 'pzc: unknown'], 3);
        $writer->close();

        self::assertSame(
            [['line' => 3, 'messages' => ['age: invalid', 'pzc: unknown'], 'row' => ['age' => 'not a number', 'pzc' => 'A1']]],
            $this->writtenRejects(),
        );
    }

    public function testRejectsAreKeptInWriteOrder(): void
    {
        $writer = $this->writer();
        $writer->start($this->import());

        $writer->write(['pzc' => 'B2'], ['pzc: unknown'], 5);
        $writer->write(['pzc' => 'A1'], ['pzc: unknown'], 2);
        $writer->close();

        self::assertSame([5, 2], array_column($this->writtenRejects(), 'line'));
    }

    public function testARejectWithoutLineHasNoLine(): void
    {
        $writer = $this->writer();
        $writer->start($this->import());

        $writer->write(['pzc' => 'A1'], ['pzc: unknown']);
        $writer->close();

        self::assertNull($this->writtenRejects()[0]['line']);
    }

    public function testAMissingCellStaysNull(): void
    {
        $writer = $this->writer();
        $writer->start($this->import());

        $writer->write(['age' => null, 'pzc' => 'A1'], ['age: missing'], 4);
        $writer->close();

        self::assertSame(['age' => null, 'pzc' => 'A1'], $this->writtenRejects()[0]['row']);
    }

    public function testARunWithoutWritesLeavesNoRejects(): void
    {
        $writer = $this->writer();
        $writer->start($this->import());

        $writer->close();

        self::assertSame([], $this->writtenRejects());
    }

    /** The writer under test; the same instance on every call within a test. */
    abstract protected function writer(): RejectWriterInterface;

    /** An import with an id that the writer can start; the same instance on every call within a test. */
    abstract protected function import(): Import;

    /**
     * The rejects of import() as the storage behind the writer holds them, oldest first.
     *
     * @return list<array{line: int|null, messages: list<string>, row: array<string, mixed>}>
     */
    abstract protected function writtenRejects(): array;
}
