<?php

declare(strict_types=1);

namespace App\Shared\Application\AccountRemoval;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Removes or clears what a context stores about an account when the account is removed (ADR 052, section 1). The
 * personal data inventory (docs/04-features/user/personal-data-inventory.md) lists what each context does.
 *
 * Called by the account removal in one transaction, before the account row itself is pseudonymised, in descending
 * priority (`#[AsTaggedItem(priority: …)]`). A participant writes with DBAL or through its own services; whatever it
 * writes must not copy a personal value of the account anywhere. Running it again for the same account changes
 * nothing more.
 */
#[AutoconfigureTag(self::TAG)]
interface AccountRemovalParticipantInterface
{
    public const string TAG = 'app.account_removal_participant';

    /**
     * Short snake_case name of the participant, used as the step name in the removal's audit entry.
     */
    public function key(): string;

    /**
     * Removes or clears the context's data of the account.
     *
     * @return array<string, int> number of rows per item (snake_case), for the removal's audit entry
     */
    public function removeForAccount(RemovedAccount $account): array;
}
