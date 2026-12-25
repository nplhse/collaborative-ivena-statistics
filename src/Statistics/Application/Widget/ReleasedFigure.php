<?php

declare(strict_types=1);

namespace App\Statistics\Application\Widget;

final readonly class ReleasedFigure implements ReleasedResultInterface
{
    /**
     * @param int|float|null $value     null when there are no cases
     * @param int            $hospitals hospitals with cases
     */
    public function __construct(
        public int|float|null $value,
        public int $cases,
        public int $hospitals,
    ) {
    }
}
