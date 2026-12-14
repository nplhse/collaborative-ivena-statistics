<?php

declare(strict_types=1);

namespace App\Statistics\Application\MessageHandler;

use App\Statistics\Application\Contract\OverviewMaterializedViewsInterface;
use App\Statistics\Application\Message\RefreshOverviewMaterializedViews;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @psalm-suppress UnusedClass Registered via #[AsMessageHandler].
 */
#[AsMessageHandler]
final readonly class RefreshOverviewMaterializedViewsHandler
{
    public function __construct(private OverviewMaterializedViewsInterface $views)
    {
    }

    /** @psalm-suppress UnusedParam The reason is only for logs and the failure transport. */
    public function __invoke(RefreshOverviewMaterializedViews $message): void
    {
        $this->views->refreshOrFail();
    }
}
