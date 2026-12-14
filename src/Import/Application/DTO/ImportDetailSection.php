<?php

declare(strict_types=1);

namespace App\Import\Application\DTO;

/**
 * Template and context of a section another context adds to the import detail page
 * (ImportDetailSectionProviderInterface).
 *
 * @psalm-suppress PossiblyUnusedProperty Consumed by the import detail template.
 */
final readonly class ImportDetailSection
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
