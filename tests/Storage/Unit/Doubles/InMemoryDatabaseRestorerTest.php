<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Doubles;

use App\Storage\Application\Contract\DatabaseRestorerInterface;
use App\Tests\Storage\Contract\DatabaseRestorerContract;
use App\Tests\Support\Storage\InMemoryDatabaseRestorer;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class InMemoryDatabaseRestorerTest extends TestCase
{
    use DatabaseRestorerContract;

    private InMemoryDatabaseRestorer $restorer;

    #[\Override]
    protected function setUp(): void
    {
        $this->restorer = new InMemoryDatabaseRestorer(['allocation' => 3], ['hospital' => 2]);
    }

    #[\Override]
    protected function restorer(): DatabaseRestorerInterface
    {
        return $this->restorer;
    }

    #[\Override]
    protected function leaveStash(string $name): void
    {
        $this->restorer->stashes[$name] = ['allocation' => 1];
    }
}
