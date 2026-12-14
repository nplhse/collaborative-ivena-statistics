<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Doubles;

use App\Import\Application\Contracts\RejectWriterInterface;
use App\Import\Domain\Entity\Import;
use App\Tests\Import\Contract\RejectWriterContract;
use App\Tests\Import\Doubles\InMemoryRejectWriter;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class InMemoryRejectWriterTest extends TestCase
{
    use RejectWriterContract;

    private InMemoryRejectWriter $writer;

    private Import $import;

    #[\Override]
    protected function setUp(): void
    {
        $this->writer = new InMemoryRejectWriter();
        $this->import = new Import();
        new \ReflectionProperty(Import::class, 'id')->setValue($this->import, 42);
    }

    public function testAcceptsWritesWithoutStart(): void
    {
        $this->writer->write(['pzc' => 'A1'], ['pzc: unknown'], 2);

        self::assertSame(1, $this->writer->getCount());
    }

    public function testHasNoPath(): void
    {
        $this->writer->start($this->import);

        self::assertNull($this->writer->getPath());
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

    #[\Override]
    protected function writtenRejects(): array
    {
        return $this->writer->all();
    }
}
