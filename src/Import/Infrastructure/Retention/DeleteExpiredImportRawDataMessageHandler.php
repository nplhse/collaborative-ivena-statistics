<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Retention;

use App\Import\Application\Message\DeleteExpiredImportRawDataMessage;
use App\Shared\Application\JobRun\CurrentJobRunInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Daily scheduler job `import_raw_data_retention` (#1574); the counters or the skip reason go to its job run (ADR 019).
 *
 * @psalm-suppress UnusedClass Registered via #[AsMessageHandler].
 */
#[AsMessageHandler]
final readonly class DeleteExpiredImportRawDataMessageHandler
{
    /** @psalm-suppress PossiblyUnusedMethod Autowired. */
    public function __construct(
        private ImportRawDataRetention $retention,
        private CurrentJobRunInterface $jobRun,
    ) {
    }

    /** @psalm-suppress UnusedParam The message type selects the handler; it carries no data. */
    public function __invoke(DeleteExpiredImportRawDataMessage $message): void
    {
        $result = $this->retention->run();
        if (null !== $result->skipReason) {
            $this->jobRun->markSkipped($result->skipReason);

            return;
        }

        $this->jobRun->addMetrics($result->metrics() + ['retention_period' => $this->retention->period()->toString()]);
    }
}
