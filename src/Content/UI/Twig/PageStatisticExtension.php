<?php

declare(strict_types=1);

namespace App\Content\UI\Twig;

use App\Statistics\AnalysisExplorer\Application\PublicAnalysis\PublicAnalysis;
use App\Statistics\AnalysisExplorer\Application\PublicAnalysis\PublicAnalysisProvider;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Separate from {@see PageExtension}, which every page uses: only pages with a statistics block need the explorer. */
final readonly class PageStatisticExtension
{
    public function __construct(
        private PublicAnalysisProvider $publicAnalysisProvider,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * The saved explorer view of a statistics block (#1801), the same result for every visitor.
     *
     * @param array<string, mixed> $data
     */
    #[\Twig\Attribute\AsTwigFunction(name: 'page_statistic')]
    public function pageStatistic(array $data): PublicAnalysis
    {
        return $this->publicAnalysisProvider->get((int) ($data['viewId'] ?? 0), $this->translator->getLocale());
    }
}
