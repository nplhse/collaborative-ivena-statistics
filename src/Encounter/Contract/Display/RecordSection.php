<?php

declare(strict_types=1);

namespace App\Encounter\Contract\Display;

/**
 * What a schema shows of its records of one encounter: a Twig template of the schema (for a bundle
 * `@<Bundle>/…`) and its variables. The template renders a block inside a card of the core.
 */
final readonly class RecordSection
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        public string $key,
        public string $template,
        public array $context = [],
    ) {
    }
}
