<?php

declare(strict_types=1);

namespace App\Tests\Import\Doubles;

use App\Import\Application\Contracts\RejectWriterInterface;
use App\Import\Domain\Entity\Import;

/**
 * Keeps rejects in memory; RejectWriterContract holds it to the expectations of the CSV and database writers.
 * Unlike those, it accepts write() without start(), so importer tests need no Import with an id.
 */
final class InMemoryRejectWriter implements RejectWriterInterface
{
    /** @var list<array{line:int|null,messages:list<string>,row:array<string,string|null>}> */
    private array $records = [];

    private int $count = 0;

    #[\Override]
    public function getType(): string
    {
        return 'in_memory';
    }

    #[\Override]
    public function start(Import $import): void
    {
        $this->count = 0;
    }

    #[\Override]
    public function write(array $row, array $messages, ?int $line = null): void
    {
        $this->records[] = [
            'line' => $line,
            'messages' => $messages,
            'row' => $row,
        ];
        ++$this->count;
    }

    #[\Override]
    public function close(): void
    {
        // no-op for memory
    }

    #[\Override]
    public function getCount(): int
    {
        return $this->count;
    }

    #[\Override]
    public function getPath(): ?string
    {
        return null;
    }

    /** @return list<array{line:int|null,messages:list<string>,row:array<string,string|null>}> */
    public function all(): array
    {
        return $this->records;
    }
}
