<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Audit\Retention;

use App\Shared\Application\Audit\Message\EraseExpiredAuditConnectionDataMessage;
use App\Shared\Application\JobRun\CurrentJobRunInterface;
use App\Shared\Infrastructure\Audit\AuditPersonalValueEraser;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Daily scheduler job `audit_connection_data_retention` (#1573, decision D10, ADR 052): IP address and user agent
 * leave the audit entries after 90 days. Action, entity, time, outcome, actor and field changes stay.
 *
 * @psalm-suppress UnusedClass Registered via #[AsMessageHandler].
 */
#[AsMessageHandler]
final readonly class EraseExpiredAuditConnectionDataMessageHandler
{
    public const int RETENTION_DAYS = 90;

    public function __construct(
        private AuditPersonalValueEraser $eraser,
        private ClockInterface $clock,
        private CurrentJobRunInterface $jobRun,
    ) {
    }

    /** @psalm-suppress UnusedParam The message type selects the handler; it carries no data. */
    public function __invoke(EraseExpiredAuditConnectionDataMessage $message): void
    {
        $cutoff = $this->clock->now()->modify(\sprintf('-%d days', self::RETENTION_DAYS));

        $this->jobRun->addMetrics([
            'entries_cleared' => $this->eraser->eraseConnectionMetadataBefore($cutoff),
            'retention_days' => self::RETENTION_DAYS,
        ]);
    }
}
