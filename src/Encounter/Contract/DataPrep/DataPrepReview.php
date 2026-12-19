<?php

declare(strict_types=1);

namespace App\Encounter\Contract\DataPrep;

use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * The page of a data preparation contribution where a hospital reviews its imported records (for `ed_visit` the match
 * review); the guide links it next to the upload (#2464).
 */
final readonly class DataPrepReview
{
    /**
     * @param string $route route of the page, without parameters
     */
    public function __construct(
        public string $route,
        public TranslatableInterface $label,
    ) {
    }
}
