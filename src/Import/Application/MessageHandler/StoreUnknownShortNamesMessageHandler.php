<?php

declare(strict_types=1);

namespace App\Import\Application\MessageHandler;

use App\Allocation\Application\Hospital\ShortName\ShortNameSightingRecorderInterface;
use App\Import\Application\Message\StoreUnknownShortNamesMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class StoreUnknownShortNamesMessageHandler
{
    public function __construct(private ShortNameSightingRecorderInterface $recorder)
    {
    }

    public function __invoke(StoreUnknownShortNamesMessage $message): void
    {
        $this->recorder->record($message->hospitalId, $message->nameRows, $message->firstRun);
    }
}
