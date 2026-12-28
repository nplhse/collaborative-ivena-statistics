<?php

declare(strict_types=1);

namespace App\Encounter\Contract\Display;

/**
 * One cell of a schema column in the Explore allocation list: a Twig template of the schema (for a bundle
 * `@<Bundle>/…`) and its variables. The template renders inline content.
 */
final readonly class EncounterListCell
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        public string $template,
        public array $context = [],
    ) {
    }
}
