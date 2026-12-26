<?php

declare(strict_types=1);

namespace App\Statistics\GenericAnalysis\Application;

use App\Shared\Application\Locale\LocaleNumberFormat;
use App\Statistics\GenericAnalysis\Domain\DTO\MetricDefinition;
use App\Statistics\GenericAnalysis\Domain\Enum\MetricFormat;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class MetricValueFormatter
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    public function format(MetricDefinition $metric, int|float|null $value): string
    {
        if (null === $value) {
            return '—';
        }

        $floatValue = (float) $value;

        return match ($metric->defaultFormat) {
            MetricFormat::Integer => LocaleNumberFormat::decimal($floatValue, 0, $this->translator->getLocale()),
            MetricFormat::Decimal => $this->formatAdaptiveNumber($floatValue, $metric->defaultPrecision),
            MetricFormat::Percent => LocaleNumberFormat::percent($floatValue, $this->resolveDecimalPlaces($floatValue, $metric->defaultPrecision), $this->translator->getLocale()),
            MetricFormat::Minutes => $this->formatAdaptiveNumber($floatValue, $metric->defaultPrecision).' min',
        };
    }

    private function formatAdaptiveNumber(float $value, int $maxPrecision): string
    {
        return LocaleNumberFormat::decimal($value, $this->resolveDecimalPlaces($value, $maxPrecision), $this->translator->getLocale());
    }

    private function resolveDecimalPlaces(float $value, int $maxPrecision): int
    {
        if ($maxPrecision <= 0 || $this->isWholeNumber($value)) {
            return 0;
        }

        $asString = rtrim(sprintf('%.'.$maxPrecision.'f', $value), '0');
        $dotPosition = strpos($asString, '.');
        $fraction = false !== $dotPosition ? substr($asString, $dotPosition + 1) : '';

        return strlen($fraction);
    }

    private function isWholeNumber(float $value): bool
    {
        return abs($value - round($value)) < 1e-9;
    }
}
