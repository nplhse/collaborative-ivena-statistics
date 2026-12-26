<?php

declare(strict_types=1);

namespace App\Shared\Application\Audit;

use App\User\Domain\Entity\User;

/**
 * What a plugin does with the audit log besides the audit attributes on its entities (plugin API, #3265).
 */
interface PluginAuditInterface
{
    /**
     * Runs the work as one named action: every audited change flushed meanwhile carries the name and the metadata.
     * The action ends when the work returns or throws. An action started inside another one replaces it until it ends.
     *
     * @template T
     *
     * @param array<string, mixed> $metadata
     * @param \Closure(): T        $work
     *
     * @return T
     */
    public function run(string $action, array $metadata, \Closure $work): mixed;

    /**
     * Appends an entry to a list in the metadata of the running action. Only changes flushed afterwards carry it.
     *
     * @param array<string, mixed> $entry
     *
     * @return bool false when no action is running; nothing is added then
     */
    public function addToRunning(string $key, array $entry): bool;

    /**
     * Runs the work in the name of a user, for example in a console command where nobody is signed in.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    public function actAs(User $user, \Closure $work): mixed;

    /**
     * Adds the entry for a row that was inserted with SQL, which the audit of entities does not see. The caller
     * flushes.
     *
     * @param class-string         $entityClass
     * @param array<string, mixed> $values      the values of the new row by property
     * @param array<string, mixed> $metadata
     */
    public function recordCreation(string $action, array $metadata, string $entityClass, string $entityId, array $values): void;
}
