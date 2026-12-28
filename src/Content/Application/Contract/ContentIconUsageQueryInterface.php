<?php

declare(strict_types=1);

namespace App\Content\Application\Contract;

use App\Content\Application\Icon\ContentIconUsage;

/** The icons stored in pages, help articles, highlight blocks and cards (#2569). */
interface ContentIconUsageQueryInterface
{
    /**
     * @return list<ContentIconUsage> pages first, then the blocks of each page translation, both by id
     */
    public function find(): array;
}
