<?php

declare(strict_types=1);

namespace App\Statistics\Application\SummarizedReport;

final readonly class ReportBuildResult
{
    public function __construct(
        public string $template,
        public object $viewModel,
        /** The report's result fails the comparison rule (#1857); the template shows the placeholder state. */
        public bool $comparisonWithheld = false,
    ) {
    }
}
