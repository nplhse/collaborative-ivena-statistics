<?php

declare(strict_types=1);

namespace App\Shared\Application\AccountRemoval;

/**
 * A participant that has work left which must not happen inside the removal's transaction, such as removing files
 * (#2504). The account removal calls afterCommit() once its transaction has committed and discard() when it rolled
 * back, so a failed removal leaves the files in place.
 */
interface AccountRemovalAfterCommitInterface
{
    /**
     * Does the deferred work. The removal is already committed, so a failure here must not throw.
     */
    public function afterCommit(): void;

    /**
     * Forgets the deferred work of a removal that rolled back.
     */
    public function discard(): void;
}
