<?php

declare(strict_types=1);

namespace App\Allocation\Application\MessageHandler;

use App\Allocation\Application\Contracts\ReferringTermRegistryInterface;
use App\Allocation\Application\Message\DeleteUnusedReferringTermsMessage;
use App\Shared\Application\JobRun\CurrentJobRunInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/** Records only the number of deleted terms, never the terms (#3279). */
#[AsMessageHandler]
final readonly class DeleteUnusedReferringTermsHandler
{
    public function __construct(
        private ReferringTermRegistryInterface $terms,
        private CurrentJobRunInterface $jobRun,
    ) {
    }

    /** @psalm-suppress UnusedParam The message type selects the handler; it carries no data. */
    public function __invoke(DeleteUnusedReferringTermsMessage $message): void
    {
        $this->jobRun->addMetrics(['terms_deleted' => $this->terms->deleteUnusedOpenTerms()]);
    }
}
