<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\HospitalNotes;

use App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use Doctrine\DBAL\Connection;

/**
 * Clears the name an author signed their notes with (#2894). The reference to the account stays, because the account
 * is pseudonymised in place (ADR 052).
 */
final readonly class HospitalNotesAccountRemover implements AccountRemovalParticipantInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'hospital_notes_test';
    }

    #[\Override]
    public function removeForAccount(RemovedAccount $account): array
    {
        return ['signatures' => (int) $this->connection->executeStatement(
            'UPDATE test_hospital_note SET signed_as = NULL WHERE author_id = :user AND signed_as IS NOT NULL',
            ['user' => $account->id],
        )];
    }
}
