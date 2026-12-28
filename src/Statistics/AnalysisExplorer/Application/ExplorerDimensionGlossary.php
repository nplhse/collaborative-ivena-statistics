<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Allocation\Application\Explore\Catalog\CatalogGlossarySlug;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The glossary page that explains the values of a dimension (#1531). A plugin names the page of its dimension itself.
 */
final readonly class ExplorerDimensionGlossary
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private ExplorerPluginDimensions $pluginDimensions,
    ) {
    }

    public function url(string $dimensionKey): ?string
    {
        $pluginPage = $this->pluginDimensions->glossaryPage($dimensionKey);
        if (null !== $pluginPage) {
            return $this->generate($pluginPage['route'], [], $pluginPage['section']);
        }

        return match (AnalysisDimensionKey::tryFrom($dimensionKey)) {
            AnalysisDimensionKey::Urgency => $this->corePage(CatalogGlossarySlug::Urgency),
            AnalysisDimensionKey::TransportType => $this->corePage(CatalogGlossarySlug::TransportType),
            AnalysisDimensionKey::HospitalTier => $this->corePage(CatalogGlossarySlug::HospitalClassifications, 'tier'),
            AnalysisDimensionKey::HospitalSize => $this->corePage(CatalogGlossarySlug::HospitalClassifications, 'size'),
            AnalysisDimensionKey::HospitalLocation => $this->corePage(CatalogGlossarySlug::HospitalClassifications, 'location'),
            // A cohort combines location and care tier, so it has no section of its own.
            AnalysisDimensionKey::HospitalCohort,
            AnalysisDimensionKey::HospitalMasterCohort => $this->corePage(CatalogGlossarySlug::HospitalClassifications),
            AnalysisDimensionKey::ClinicalResources,
            AnalysisDimensionKey::ClinicalFeatures,
            AnalysisDimensionKey::Resus,
            AnalysisDimensionKey::Cathlab,
            AnalysisDimensionKey::Cpr,
            AnalysisDimensionKey::Ventilation,
            AnalysisDimensionKey::Shock,
            AnalysisDimensionKey::WithPhysician,
            AnalysisDimensionKey::Pregnancy,
            AnalysisDimensionKey::WorkAccident,
            AnalysisDimensionKey::Infection => $this->corePage(CatalogGlossarySlug::ClinicalIndicators),
            default => null,
        };
    }

    private function corePage(CatalogGlossarySlug $slug, ?string $section = null): string
    {
        return $this->generate('app_help_glossary_show', ['slug' => $slug->value], $section);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function generate(string $route, array $parameters, ?string $section): string
    {
        return $this->urlGenerator->generate($route, null === $section ? $parameters : [...$parameters, '_fragment' => $section]);
    }
}
