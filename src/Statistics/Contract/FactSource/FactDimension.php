<?php

declare(strict_types=1);

namespace App\Statistics\Contract\FactSource;

use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * A dimension of an encounter fact source for the Analysis Explorer (ADR 059, "Fact sources and matching"). The column
 * holds one bucket key per row; NULL or any text that is not a bucket key counts as missing. The buckets are listed in
 * display order.
 */
final readonly class FactDimension
{
    /**
     * @param string           $key             the statistics key, `<plugin key>.<name>`
     * @param string           $column          the column of the fact source that holds the bucket key
     * @param list<FactBucket> $buckets
     * @param string|null      $glossaryRoute   route without parameters of the glossary page that explains the values;
     *                                          every signed-in user may open it
     * @param string|null      $glossarySection anchor on that page
     */
    public function __construct(
        public string $key,
        public string $column,
        public TranslatableInterface $label,
        public array $buckets,
        public ?string $glossaryRoute = null,
        public ?string $glossarySection = null,
    ) {
    }
}
