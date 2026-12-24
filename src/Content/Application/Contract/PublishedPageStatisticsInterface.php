<?php

declare(strict_types=1);

namespace App\Content\Application\Contract;

interface PublishedPageStatisticsInterface
{
    /**
     * Ids of the saved explorer views in enabled statistics blocks of published pages, each one once.
     *
     * @return list<int>
     */
    public function viewIds(): array;
}
