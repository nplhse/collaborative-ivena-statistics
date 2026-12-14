<?php

declare(strict_types=1);

namespace App\Engagement\Domain\Entity;

use App\Allocation\Domain\Entity\Hospital;
use App\Engagement\Domain\Enum\MonthlyReminderDispatchStatus;
use App\Engagement\Infrastructure\Repository\MonthlyReminderDispatchRepository;
use App\Shared\Infrastructure\Audit\Attribute as Audit;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[Audit\Audited]
#[ORM\Entity(repositoryClass: MonthlyReminderDispatchRepository::class)]
#[ORM\Table(name: 'monthly_reminder_dispatch')]
#[ORM\UniqueConstraint(name: 'uniq_monthly_reminder_dispatch', columns: ['hospital_id', 'reporting_period', 'trigger'])]
#[ORM\Index(name: 'idx_monthly_reminder_dispatch_hospital', columns: ['hospital_id'])]
class MonthlyReminderDispatch
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Hospital::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Hospital $hospital,
        #[ORM\Column(length: 7)]
        private string $reportingPeriod,
        #[ORM\Column(length: 16)]
        private string $trigger,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $sentAt,
        #[ORM\Column(length: 16, enumType: MonthlyReminderDispatchStatus::class, options: ['default' => 'queued'])]
        private MonthlyReminderDispatchStatus $status = MonthlyReminderDispatchStatus::Queued,
        /**
         * Account the reminder went to (ADR 052, section 10); the address is read from the account when sending. A plain
         * id without foreign key, because Engagement does not depend on User; null when the account was hard deleted
         * or for dispatches whose address matched no account.
         */
        #[ORM\Column(nullable: true)]
        private ?int $recipientId = null,
        #[ORM\Column(type: Types::TEXT, nullable: true)]
        private ?string $failureReason = null,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        private ?\DateTimeImmutable $deliveredAt = null,
        /** Identifies the current send attempt; a reused dispatch gets a new one with every attempt. */
        #[ORM\Column(length: 36, nullable: true)]
        private ?string $attemptId = null,
    ) {
    }

    public function getAttemptId(): ?string
    {
        return $this->attemptId;
    }

    /**
     * Starts a new send attempt. Failures of earlier attempts carry their own id and no longer apply.
     */
    public function startAttempt(string $attemptId): void
    {
        $this->attemptId = $attemptId;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getHospital(): Hospital
    {
        return $this->hospital;
    }

    public function getReportingPeriod(): string
    {
        return $this->reportingPeriod;
    }

    public function getTrigger(): string
    {
        return $this->trigger;
    }

    public function getSentAt(): \DateTimeImmutable
    {
        return $this->sentAt;
    }

    public function getStatus(): MonthlyReminderDispatchStatus
    {
        return $this->status;
    }

    public function getRecipientId(): ?int
    {
        return $this->recipientId;
    }

    public function getFailureReason(): ?string
    {
        return $this->failureReason;
    }

    public function getDeliveredAt(): ?\DateTimeImmutable
    {
        return $this->deliveredAt;
    }

    public function markSent(\DateTimeImmutable $deliveredAt): void
    {
        $this->status = MonthlyReminderDispatchStatus::Sent;
        $this->deliveredAt = $deliveredAt;
        $this->failureReason = null;
    }

    public function markFailed(string $failureReason): void
    {
        $this->status = MonthlyReminderDispatchStatus::Failed;
        $this->failureReason = $failureReason;
    }

    public function prepareForSend(?int $recipientId, \DateTimeImmutable $queuedAt): void
    {
        $this->recipientId = $recipientId;
        $this->sentAt = $queuedAt;
        $this->status = MonthlyReminderDispatchStatus::Queued;
        $this->failureReason = null;
        $this->deliveredAt = null;
    }
}
