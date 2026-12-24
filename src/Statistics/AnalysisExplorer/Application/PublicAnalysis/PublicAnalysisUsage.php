<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application\PublicAnalysis;

/**
 * The pages whose statistics blocks show a saved view (#1801).
 */
final readonly class PublicAnalysisUsage
{
    /**
     * @param list<string> $pageTitles pages the current user may open
     * @param int          $otherPages number of further pages, for example drafts
     */
    public function __construct(
        public array $pageTitles,
        public int $otherPages,
    ) {
    }

    public function isUsed(): bool
    {
        return [] !== $this->pageTitles || $this->otherPages > 0;
    }
}
