<?php

declare(strict_types=1);

namespace App\Tests\Support\Storage;

use App\Storage\Application\Backup\BackupFailed;
use App\Storage\Application\Contract\DatabaseRestorerInterface;

/**
 * Records what a restore does to the database; the "database" is the row count per table. Behaves like
 * PostgresDatabaseRestorer (see DatabaseRestorerContract): stash() moves the rows aside under the name of the stash
 * and leaves an empty database, rollback() brings them back, discard() drops them (#1897).
 */
final class InMemoryDatabaseRestorer implements DatabaseRestorerInterface
{
    /** @var list<string> */
    public array $calls = [];

    /** @var ?\Closure(): void runs inside restore(), e.g. to fail it */
    public ?\Closure $onRestore = null;

    public bool $failRollback = false;

    public bool $failDiscard = false;

    /** @var array<string, array<string, int>> rows per stash name, like the schemas moved aside */
    public array $stashes = [];

    /**
     * @param array<string, int> $current  rows of the current database
     * @param array<string, int> $restored rows the restore produces
     */
    public function __construct(
        public array $current = ['allocation' => 9],
        public array $restored = ['allocation' => 4, 'hospital' => 2],
    ) {
    }

    #[\Override]
    public function target(): string
    {
        return 'app on db:5432';
    }

    #[\Override]
    public function preflight(): string
    {
        $this->calls[] = 'preflight';

        return 'pg_restore 18';
    }

    #[\Override]
    public function clear(): void
    {
        $this->calls[] = 'clear';
        $this->current = [];
    }

    #[\Override]
    public function stash(string $suffix): string
    {
        $this->calls[] = 'stash '.$suffix;
        $stash = 'pre_restore_'.$suffix;
        if (1 !== preg_match('/^[a-z0-9_]+$/', $stash)) {
            throw new BackupFailed(\sprintf('"%s" is not a valid schema name.', $stash));
        }

        if (\array_key_exists($stash, $this->stashes)) {
            throw new BackupFailed(\sprintf('The schema %s already exists.', $stash));
        }

        $this->stashes[$stash] = $this->current;
        $this->current = [];

        return $stash;
    }

    #[\Override]
    public function restore(string $dumpFile): void
    {
        $this->calls[] = 'restore '.basename($dumpFile);
        if ($this->onRestore instanceof \Closure) {
            ($this->onRestore)();
        }
        $this->current = $this->restored;
    }

    #[\Override]
    public function tableRows(): array
    {
        return $this->current;
    }

    #[\Override]
    public function rollback(string $stash): void
    {
        $this->calls[] = 'rollback '.$stash;
        if ($this->failRollback) {
            throw new BackupFailed('rename failed.');
        }

        if (!\array_key_exists($stash, $this->stashes)) {
            throw new BackupFailed(\sprintf('The previous schema could not be moved back. schema "%s" does not exist', $stash));
        }

        $this->current = $this->stashes[$stash];
        unset($this->stashes[$stash]);
    }

    #[\Override]
    public function discard(string $stash): void
    {
        $this->calls[] = 'discard '.$stash;
        if ($this->failDiscard) {
            throw new BackupFailed('permission denied.');
        }

        if (!\array_key_exists($stash, $this->stashes)) {
            throw new BackupFailed(\sprintf('The previous schema could not be dropped. schema "%s" does not exist', $stash));
        }

        unset($this->stashes[$stash]);
    }
}
