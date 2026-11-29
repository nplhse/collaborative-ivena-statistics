<?php

declare(strict_types=1);

namespace App\Statistics\Application\SummarizedReport\TransportTimeProfile;

use App\Statistics\Application\ComparisonPrivacyGate;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\SummarizedReport\ReportBuildResult;
use App\Statistics\Application\SummarizedReport\ReportTypeInterface;

final readonly class TransportTimeProfileReportType implements ReportTypeInterface
{
    public function __construct(
        private TransportTimeProfileBuilder $builder,
        private ComparisonPrivacyGate $comparisonPrivacyGate,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'transport_time_profile';
    }

    #[\Override]
    public function labelTranslationKey(): string
    {
        return 'stats.reports.types.transport_time_profile.label';
    }

    #[\Override]
    public function descriptionTranslationKey(): string
    {
        return 'stats.reports.types.transport_time_profile.description';
    }

    #[\Override]
    public function supports(StatisticsFilter $filter): bool
    {
        return true;
    }

    #[\Override]
    public function build(StatisticsContext $context, string $locale, array $options = []): ReportBuildResult
    {
        return new ReportBuildResult(
            '@Statistics/reports/types/transport_time_profile.html.twig',
            $this->builder->build($context, $locale),
            $this->isComparisonWithheld($context, $options),
        );
    }

    #[\Override]
    public function isComparisonWithheld(StatisticsContext $context, array $options = []): bool
    {
        unset($options);

        $population = $this->builder->population($context);

        return $this->comparisonPrivacyGate->isWithheld($context->user, $population->scope, $population->period);
    }
}
