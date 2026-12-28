<?php

declare(strict_types=1);

namespace App\Engagement\Infrastructure\HospitalDataRemoval;

use App\Engagement\Domain\Entity\MonthlyReminderDispatch;
use App\Shared\Application\HospitalDataRemoval\HospitalDataRemovalParticipantInterface;
use App\Shared\Infrastructure\Audit\AuditPersonalValueEraser;
use Doctrine\DBAL\Connection;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Deletes the upload reminders sent for a hospital (#1539, ADR 052 section 9); their audit entries lose `changes`.
 */
final readonly class EngagementHospitalDataRemovalParticipant implements HospitalDataRemovalParticipantInterface
{
    public function __construct(
        private Connection $connection,
        private AuditPersonalValueEraser $auditEraser,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'engagement';
    }

    #[\Override]
    public function label(): TranslatableInterface
    {
        return new TranslatableMessage('hospital_data_removal.step.engagement', [], 'allocation');
    }

    #[\Override]
    public function countForHospital(int $hospitalId): array
    {
        return ['reminder_dispatches' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM monthly_reminder_dispatch WHERE hospital_id = :hospital', ['hospital' => $hospitalId])];
    }

    #[\Override]
    public function removeForHospital(int $hospitalId): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->connection->fetchFirstColumn('SELECT id FROM monthly_reminder_dispatch WHERE hospital_id = :hospital', ['hospital' => $hospitalId]);
        $removed = (int) $this->connection->executeStatement('DELETE FROM monthly_reminder_dispatch WHERE hospital_id = :hospital', ['hospital' => $hospitalId]);
        $this->auditEraser->clearChangesOfEntities(MonthlyReminderDispatch::class, $ids);

        return ['reminder_dispatches' => $removed];
    }
}
