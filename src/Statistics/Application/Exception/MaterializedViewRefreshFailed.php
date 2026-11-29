<?php

declare(strict_types=1);

namespace App\Statistics\Application\Exception;

final class MaterializedViewRefreshFailed extends \RuntimeException
{
    /**
     * @param list<string> $views
     */
    public static function forViews(array $views): self
    {
        return new self(sprintf('Materialized views could not be refreshed: %s', implode(', ', $views)));
    }
}
