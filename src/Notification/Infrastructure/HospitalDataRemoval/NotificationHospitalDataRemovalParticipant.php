<?php

declare(strict_types=1);

namespace App\Notification\Infrastructure\HospitalDataRemoval;

use App\Shared\Application\HospitalDataRemoval\HospitalDataRemovalParticipantInterface;
use Doctrine\DBAL\Connection;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Deletes the notifications about a hospital (#1539, ADR 052 section 9): those scoped to it (import runs, first
 * import, upload reminders), those that name it by id (`parameters.hospitalId`) and those that refer to it
 * (`metadata.reference` = `hospital:<id>`, such as the encounter key change).
 */
final readonly class NotificationHospitalDataRemovalParticipant implements HospitalDataRemovalParticipantInterface
{
    private const string MATCH = "(access_scope = 'hospital' AND scope_reference_id = :hospital)
        OR parameters::jsonb ->> 'hospitalId' = CAST(:hospital AS text)
        OR metadata::jsonb ->> 'reference' = 'hospital:' || CAST(:hospital AS text)";

    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'notifications';
    }

    #[\Override]
    public function label(): TranslatableInterface
    {
        return new TranslatableMessage('hospital_data_removal.step.notifications', [], 'allocation');
    }

    #[\Override]
    public function countForHospital(int $hospitalId): array
    {
        return ['notifications' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM notification WHERE '.self::MATCH, ['hospital' => $hospitalId])];
    }

    #[\Override]
    public function removeForHospital(int $hospitalId): array
    {
        return ['notifications' => (int) $this->connection->executeStatement('DELETE FROM notification WHERE '.self::MATCH, ['hospital' => $hospitalId])];
    }
}
