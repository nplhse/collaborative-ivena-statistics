<?php

declare(strict_types=1);

namespace App\Statistics\Application\Contract;

interface OverviewMaterializedViewsInterface
{
    /**
     * Refreshes the overview materialized views now. When a view fails, a retrying refresh message is queued instead.
     *
     * @return bool true when every view was refreshed now
     */
    public function refreshOrDefer(string $reason): bool;

    /**
     * Refreshes the overview materialized views and throws when one of them fails.
     *
     * @throws \App\Statistics\Application\Exception\MaterializedViewRefreshFailed
     */
    public function refreshOrFail(): void;

    /**
     * Overview views whose content differs from what the projection gives now.
     *
     * @return list<string>
     */
    public function driftedViews(): array;
}
