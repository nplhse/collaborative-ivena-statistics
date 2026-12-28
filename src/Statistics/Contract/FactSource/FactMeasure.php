<?php

declare(strict_types=1);

namespace App\Statistics\Contract\FactSource;

use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * A duration of an encounter fact source, in minutes, for the box plot of the Analysis Explorer. The column holds the
 * minutes as a number; NULL and negative values count as missing.
 */
final readonly class FactMeasure
{
    /**
     * @param string $key    the statistics key, `<plugin key>.<name>`
     * @param string $column the column of the fact source that holds the minutes
     */
    public function __construct(
        public string $key,
        public string $column,
        public TranslatableInterface $label,
    ) {
    }
}
