<?php

declare(strict_types=1);

namespace App\Statistics\HospitalPopulation\Application;

use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalSize;
use App\Allocation\Domain\Enum\HospitalTier;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Translated names of the hospital categories, with the texts of the case flow page (#3233).
 */
final readonly class HospitalCategoryLabels
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param string $tier a value of {@see HospitalTier}; any other value is an unknown tier
     */
    public function tier(string $tier): string
    {
        return $this->translate(match (HospitalTier::tryFrom($tier)) {
            HospitalTier::BASIC => 'stats.case_flow.tier.basic',
            HospitalTier::EXTENDED => 'stats.case_flow.tier.extended',
            HospitalTier::FULL => 'stats.case_flow.tier.full',
            null => 'stats.hospital_population.beds_grouped_boxplot.care_level_unknown',
        });
    }

    /**
     * @param string $size a value of {@see HospitalSize}
     */
    public function size(string $size): string
    {
        return $this->translate(match (HospitalSize::from($size)) {
            HospitalSize::SMALL => 'stats.case_flow.size.small',
            HospitalSize::MEDIUM => 'stats.case_flow.size.medium',
            HospitalSize::LARGE => 'stats.case_flow.size.large',
        });
    }

    /**
     * @param string $location a value of {@see HospitalLocation}
     */
    public function location(string $location): string
    {
        return $this->translate(match (HospitalLocation::from($location)) {
            HospitalLocation::RURAL => 'stats.case_flow.location.rural',
            HospitalLocation::MIXED => 'stats.case_flow.location.mixed',
            HospitalLocation::URBAN => 'stats.case_flow.location.urban',
        });
    }

    private function translate(string $key): string
    {
        return $this->translator->trans($key, [], 'statistics');
    }
}
