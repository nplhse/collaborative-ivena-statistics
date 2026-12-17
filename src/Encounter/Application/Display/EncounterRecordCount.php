<?php

declare(strict_types=1);

namespace App\Encounter\Application\Display;

use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * The records of one schema at one encounter, shown as a badge in the encounter list of the back office (#2698).
 *
 * @psalm-suppress PossiblyUnusedProperty Read by the template of the list.
 */
final readonly class EncounterRecordCount
{
    public function __construct(
        public string $schema,
        public TranslatableInterface $label,
        public int $count,
    ) {
    }
}
