<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisFilter;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ExplorerFilterBadgePresenter implements ExplorerAnalysisSummaryFilterLabelsInterface
{
    public function __construct(
        private AnalysisFilterChoiceProvider $choiceProvider,
        private TranslatorInterface $translator,
        private ExplorerPluginDimensions $pluginDimensions,
    ) {
    }

    /**
     * @return list<array{key: string, label: string, value: string}>
     */
    #[\Override]
    public function present(AnalysisViewConfig $config, ?string $locale = null): array
    {
        $badges = [];
        foreach ($config->filters as $filter) {
            $badges[] = [
                'key' => $filter->dimensionKey,
                'label' => $this->dimensionLabel($filter->dimensionKey, $locale),
                'value' => $this->valueLabel($filter, $locale),
            ];
        }

        return $badges;
    }

    private function dimensionLabel(string $dimensionKey, ?string $locale): string
    {
        $pluginLabel = $this->pluginDimensions->label($dimensionKey);
        if ($pluginLabel instanceof TranslatableInterface) {
            return $pluginLabel->trans($this->translator, $locale);
        }

        if ('indication_group' === $dimensionKey) {
            return $this->translator->trans('label.indication_group', [], 'messages', $locale);
        }

        $explorerKey = 'stats.analysis_explorer.dimension.'.$dimensionKey;
        $translated = $this->translator->trans($explorerKey, [], 'statistics', $locale);
        if ($translated !== $explorerKey) {
            return $translated;
        }

        $messageKey = 'label.'.$dimensionKey;
        $messageTranslated = $this->translator->trans($messageKey, [], 'messages', $locale);
        if ($messageTranslated !== $messageKey) {
            return $messageTranslated;
        }

        return $dimensionKey;
    }

    private function valueLabel(AnalysisFilter $filter, ?string $locale): string
    {
        $bucketLabel = \is_string($filter->value) ? $this->pluginDimensions->bucketLabel($filter->dimensionKey, $filter->value) : null;
        if ($bucketLabel instanceof TranslatableInterface) {
            return $bucketLabel->trans($this->translator, $locale);
        }

        return match ($filter->dimensionKey) {
            'department' => $this->singleChoiceLabel($this->choiceProvider->departmentChoices(), $filter->value),
            'speciality' => $this->singleChoiceLabel($this->choiceProvider->specialityChoices(), $filter->value),
            'assignment' => $this->entityListLabel($this->choiceProvider->assignmentChoices(), $filter->value),
            'urgency' => $this->singleChoiceLabel($this->choiceProvider->urgencyChoices(), $filter->value),
            'transport_type' => $this->singleChoiceLabel($this->choiceProvider->transportTypeChoices(), $filter->value),
            'gender' => $this->singleChoiceLabel($this->choiceProvider->genderChoices(), $filter->value),
            'age_group' => $this->singleChoiceLabel($this->choiceProvider->ageGroupChoices(), $filter->value),
            'indication' => $this->singleChoiceLabel($this->choiceProvider->indicationChoices(), $filter->value),
            'secondary_indication' => $this->singleChoiceLabel($this->choiceProvider->indicationChoices(), $filter->value),
            'indication_group' => $this->singleChoiceLabel($this->choiceProvider->indicationGroupChoices(), $filter->value),
            'resus', 'cpr', 'ventilation' => $this->booleanLabel($filter->value, $locale),
            default => \is_array($filter->value) ? implode(', ', array_map(strval(...), $filter->value)) : (string) $filter->value,
        };
    }

    /**
     * @param array<int|string, string>             $choices
     * @param int|string|bool|list<int|string|bool> $value
     */
    private function entityListLabel(array $choices, int|string|bool|array $value): string
    {
        $values = \is_array($value) ? $value : [$value];
        $labels = [];
        foreach ($values as $item) {
            $key = \is_int($item) ? $item : (int) $item;
            $labels[] = $choices[$key] ?? (string) $item;
        }

        return implode(', ', $labels);
    }

    /**
     * @param array<int|string, string>             $choices
     * @param int|string|bool|list<int|string|bool> $value
     */
    private function singleChoiceLabel(array $choices, int|string|bool|array $value): string
    {
        if (\is_array($value)) {
            return $this->entityListLabel($choices, $value);
        }

        $key = \is_int($value) ? $value : (is_numeric((string) $value) ? (int) $value : (string) $value);

        return $choices[$key] ?? (string) $value;
    }

    /**
     * @param int|string|bool|list<int|string|bool> $value
     */
    private function booleanLabel(int|string|bool|array $value, ?string $locale): string
    {
        if (\is_array($value)) {
            $value = $value[0] ?? 0;
        }

        $normalized = \is_bool($value) ? ($value ? 1 : 0) : (int) $value;

        return 1 === $normalized
            ? $this->translator->trans('label.yes', [], 'messages', $locale)
            : $this->translator->trans('label.no', [], 'messages', $locale);
    }
}
