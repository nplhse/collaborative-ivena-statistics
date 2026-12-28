<?php

declare(strict_types=1);

namespace App\User\Infrastructure\HospitalDataRemoval;

use App\Shared\Application\HospitalDataRemoval\HospitalDataRemovalParticipantInterface;
use App\Shared\Infrastructure\Audit\AuditPersonalValueEraser;
use App\User\Domain\Entity\TermsAcceptance;
use Doctrine\DBAL\Connection;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Deletes the confirmations of the upload authority for a hospital (#1539, ADR 052 section 9): they were the proof
 * for the hospital's uploads, which are gone. Their audit entries lose `changes`.
 */
final readonly class UserHospitalDataRemovalParticipant implements HospitalDataRemovalParticipantInterface
{
    public function __construct(
        private Connection $connection,
        private AuditPersonalValueEraser $auditEraser,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'user';
    }

    #[\Override]
    public function label(): TranslatableInterface
    {
        return new TranslatableMessage('hospital_data_removal.step.user', [], 'allocation');
    }

    #[\Override]
    public function countForHospital(int $hospitalId): array
    {
        return ['upload_authorities' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM terms_acceptance WHERE hospital_id = :hospital', ['hospital' => $hospitalId])];
    }

    #[\Override]
    public function removeForHospital(int $hospitalId): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->connection->fetchFirstColumn('SELECT id FROM terms_acceptance WHERE hospital_id = :hospital', ['hospital' => $hospitalId]);
        $removed = (int) $this->connection->executeStatement('DELETE FROM terms_acceptance WHERE hospital_id = :hospital', ['hospital' => $hospitalId]);
        $this->auditEraser->clearChangesOfEntities(TermsAcceptance::class, $ids);

        return ['upload_authorities' => $removed];
    }
}
