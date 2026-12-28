<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application\PublicAnalysis;

/**
 * A saved view an editor can choose for a public page (#1801).
 */
final readonly class PublicAnalysisViewChoice
{
    public function __construct(
        public int $id,
        public string $title,
        /** Username; null when the account was deleted. */
        public ?string $author,
        public bool $isOwn,
    ) {
    }
}
