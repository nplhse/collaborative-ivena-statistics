<?php

declare(strict_types=1);

namespace App\Statistics\Contract\FactSource;

use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * One value of a fact dimension. The key is the text the fact source stores in the dimension's column; it is stable,
 * because saved analyses and filters refer to it (ADR 059, "Saved analyses").
 */
final readonly class FactBucket
{
    public function __construct(
        public string $key,
        public TranslatableInterface $label,
    ) {
    }
}
