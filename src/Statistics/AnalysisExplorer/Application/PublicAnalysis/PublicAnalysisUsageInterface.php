<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application\PublicAnalysis;

/**
 * Implemented by Content, so that Statistics does not depend on pages.
 */
interface PublicAnalysisUsageInterface
{
    public function ofView(int $viewId, string $locale): PublicAnalysisUsage;
}
