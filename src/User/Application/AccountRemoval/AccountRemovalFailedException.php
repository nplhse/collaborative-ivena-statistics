<?php

declare(strict_types=1);

namespace App\User\Application\AccountRemoval;

/**
 * A step of the account removal failed (ADR 052, section 5). The removal was rolled back, the account is unchanged,
 * and the failed attempt is recorded in the audit log.
 */
final class AccountRemovalFailedException extends \RuntimeException
{
    public function __construct(string $failedStep, \Throwable $previous)
    {
        parent::__construct(\sprintf('The account removal failed in step "%s".', $failedStep), previous: $previous);
    }
}
