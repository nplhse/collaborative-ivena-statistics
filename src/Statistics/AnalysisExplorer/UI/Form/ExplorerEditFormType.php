<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\UI\Form;

use App\Statistics\AnalysisExplorer\Application\AnalysisAxisResolver;
use App\Statistics\AnalysisExplorer\Application\AnalysisFilterChoiceProvider;
use App\Statistics\AnalysisExplorer\Application\Comparison\ExplorerReferenceComparisonPolicy;
use App\Statistics\AnalysisExplorer\Application\DataSourceCapabilitiesRegistry;
use App\Statistics\AnalysisExplorer\Application\ExplorerColumnGrainResolver;
use App\Statistics\AnalysisExplorer\Application\ExplorerConfigPreviewFactory;
use App\Statistics\AnalysisExplorer\Application\ExplorerEditChoicePresenter;
use App\Statistics\AnalysisExplorer\Application\ExplorerEditFormFilterFieldMapper;
use App\Statistics\AnalysisExplorer\Application\ExplorerMetricCapabilityPolicy;
use App\Statistics\AnalysisExplorer\Application\ExplorerStatisticsFilterInputFactory;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ChartPresentationType;
use App\Statistics\AnalysisExplorer\Domain\Enum\ExplorerChartRowLimit;
use App\Statistics\AnalysisExplorer\Domain\Enum\ExplorerHospitalPopulationMode;
use App\Statistics\AnalysisExplorer\Domain\Enum\TableLayout;
use App\Statistics\AnalysisExplorer\UI\Form\Data\ExplorerEditFormData;
use App\Statistics\Application\StatisticsFilterFactory;
use App\Statistics\UI\Application\StatisticsFilterScopeChoicePolicy;
use App\Statistics\UI\Application\StatisticsFilterSide;
use App\Statistics\UI\Form\PreTranslatedChoiceType;
use App\Statistics\UI\Form\StatisticsScopePeriodType;
use App\User\Domain\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @extends AbstractType<ExplorerEditFormData>
 */
final class ExplorerEditFormType extends AbstractType
{
    private const string NONE_COLUMN = '';

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly DataSourceCapabilitiesRegistry $capabilitiesRegistry,
        private readonly ExplorerConfigPreviewFactory $previewFactory,
        private readonly ExplorerColumnGrainResolver $columnGrainResolver,
        private readonly ExplorerMetricCapabilityPolicy $metricCapabilityPolicy,
        private readonly ExplorerEditChoicePresenter $editChoicePresenter,
        private readonly ExplorerStatisticsFilterInputFactory $filterInputFactory,
        private readonly StatisticsFilterFactory $statisticsFilterFactory,
        private readonly AnalysisAxisResolver $axisResolver,
        private readonly Security $security,
        private readonly AnalysisFilterChoiceProvider $filterChoiceProvider,
        private readonly ExplorerEditFormFilterFieldMapper $filterFieldMapper,
        private readonly ExplorerReferenceComparisonPolicy $referenceComparisonPolicy,
    ) {
    }

    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var string $locale */
        $locale = $options['locale'];

        $builder
            ->add('scopePeriod', StatisticsScopePeriodType::class, [
                'side' => StatisticsFilterSide::Primary,
                'locale' => $locale,
                'scope_choice_policy' => StatisticsFilterScopeChoicePolicy::AllocationStatistics,
            ])
            ->add('rowDimension', PreTranslatedChoiceType::class, ['label' => 'stats.analysis_explorer.edit.rows', 'choices' => []])
            ->add('rowGrain', PreTranslatedChoiceType::class, ['label' => 'stats.analysis_explorer.edit.row_grain', 'choices' => []])
            ->add('columnDimension', PreTranslatedChoiceType::class, ['label' => 'stats.analysis_explorer.edit.columns', 'choices' => []])
            ->add('columnGrain', PreTranslatedChoiceType::class, ['label' => 'stats.analysis_explorer.edit.column_grain', 'choices' => []])
            ->add('metric', PreTranslatedChoiceType::class, ['label' => 'stats.analysis_explorer.edit.metric', 'choices' => []])
            ->add('showPercentOfTotal', CheckboxType::class, [
                'label' => 'stats.analysis_explorer.edit.show_percent_of_total',
                'required' => false,
            ])
            ->add('chartType', PreTranslatedChoiceType::class, ['label' => 'stats.analysis_explorer.edit.chart_type', 'choices' => []])
            ->add('tableLayout', PreTranslatedChoiceType::class, ['label' => 'stats.analysis_explorer.edit.table_layout', 'choices' => []])
            ->add('chartRowLimit', PreTranslatedChoiceType::class, ['label' => 'stats.generic_analysis.table.row_limit_label', 'choices' => []])
            ->add('hospitalPopulation', PreTranslatedChoiceType::class, ['label' => 'stats.analysis_explorer.edit.hospital_population', 'choices' => []])
            ->add('referenceComparison', CheckboxType::class, [
                'label' => 'stats.analysis_explorer.edit.section.reference_comparison',
                'mapped' => false,
                'required' => false,
            ])
            ->add('referenceHospitals', PreTranslatedChoiceType::class, [
                'label' => 'stats.analysis_explorer.edit.reference_hospitals',
                'choices' => [],
                'multiple' => true,
                'expanded' => true,
                'required' => false,
            ])
            ->add('additionalTableMetrics', PreTranslatedChoiceType::class, [
                'label' => 'stats.analysis_explorer.edit.additional_table_metrics',
                'choices' => [],
                'multiple' => true,
                'expanded' => true,
                'required' => false,
            ])
            ->add('filterDepartmentId', PreTranslatedChoiceType::class, $this->messagesField(['label' => 'label.department', 'choices' => [], 'required' => false, 'placeholder' => 'label.all_departments']))
            ->add('filterSpecialityId', PreTranslatedChoiceType::class, $this->messagesField(['label' => 'label.speciality', 'choices' => [], 'required' => false, 'placeholder' => 'label.all_specialities']))
            ->add('filterUrgency', PreTranslatedChoiceType::class, $this->messagesField(['label' => 'label.urgency', 'choices' => [], 'required' => false, 'placeholder' => 'label.all_urgencies']))
            ->add('filterTransportType', PreTranslatedChoiceType::class, $this->messagesField(['label' => 'label.transport_type', 'choices' => [], 'required' => false, 'placeholder' => 'label.all_transport_types']))
            ->add('filterGender', PreTranslatedChoiceType::class, $this->messagesField(['label' => 'label.gender', 'choices' => [], 'required' => false, 'placeholder' => 'label.all_genders']))
            ->add('filterAgeGroup', PreTranslatedChoiceType::class, $this->messagesField(['label' => 'label.age_group', 'choices' => [], 'required' => false, 'placeholder' => 'label.all_age_groups', 'help' => 'stats.filter.age_group.missing_age_hint']))
            ->add('filterResus', PreTranslatedChoiceType::class, $this->messagesField(['label' => 'label.requires_resus', 'choices' => [], 'required' => false, 'placeholder' => 'label.all']))
            ->add('filterCpr', PreTranslatedChoiceType::class, $this->messagesField(['label' => 'label.is_cpr', 'choices' => [], 'required' => false, 'placeholder' => 'label.all']))
            ->add('filterVentilation', PreTranslatedChoiceType::class, $this->messagesField(['label' => 'label.is_ventilated', 'choices' => [], 'required' => false, 'placeholder' => 'label.all']))
            ->add('filterAssignmentId', PreTranslatedChoiceType::class, $this->messagesField(['label' => 'label.assignment', 'choices' => [], 'required' => false, 'placeholder' => 'label.all_assignments']))
            ->add('filterIndicationId', PreTranslatedChoiceType::class, $this->messagesField(['label' => 'label.indication', 'choices' => [], 'required' => false, 'placeholder' => 'label.all_indications']))
            ->add('filterSecondaryIndicationId', PreTranslatedChoiceType::class, $this->messagesField(['label' => 'label.secondary_indication', 'choices' => [], 'required' => false, 'placeholder' => 'label.all_secondary_indications']))
            ->add('filterIndicationGroupId', PreTranslatedChoiceType::class, $this->messagesField(['label' => 'label.indication_group', 'choices' => [], 'required' => false, 'placeholder' => 'label.all_indication_groups']))
            ->add('pluginFilters', ExplorerPluginFiltersType::class)
        ;

        $scopePeriodField = $builder->get('scopePeriod');
        $scopePeriodField->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event): void {
            $data = $event->getData();
            if (!\is_array($data)) {
                return;
            }

            if (isset($data['scopeDetail']) && (\is_int($data['scopeDetail']) || \is_float($data['scopeDetail']))) {
                $data['scopeDetail'] = (string) $data['scopeDetail'];
                $event->setData($data);
            }
        });

        $builder->addEventListener(FormEvents::PRE_SUBMIT, function (FormEvent $event) use ($locale): void {
            $submitted = $event->getData();
            if (!\is_array($submitted)) {
                return;
            }

            $current = $event->getForm()->getData();
            if (!$current instanceof ExplorerEditFormData) {
                return;
            }

            $submitted = $this->withDefaultMatrixLayout($submitted, $current);
            $submitted = $this->withComparisonDefaults($submitted, $current);
            $preview = $this->previewFromSubmitted($submitted, $current);

            /** @var \Symfony\Component\Form\FormInterface<ExplorerEditFormData> $form */
            $form = $event->getForm();
            $adjusted = $this->configureDynamicChoices($form, $preview, $locale);
            if ($adjusted->hospitalPopulation !== $preview->hospitalPopulation) {
                $submitted['hospitalPopulation'] = $adjusted->hospitalPopulation;
            }
            $event->setData($submitted);
        });

        // The column field is disabled while comparing (#1346), and Symfony does not write a disabled field back.
        $builder->addEventListener(FormEvents::SUBMIT, static function (FormEvent $event): void {
            $data = $event->getData();
            if ($data instanceof ExplorerEditFormData && [] !== $data->referenceHospitals) {
                $data->columnDimension = null;
                $data->columnGrain = null;
            }
        });

        $builder->addEventListener(FormEvents::PRE_SET_DATA, function (FormEvent $event) use ($locale): void {
            $formData = $event->getData();
            if (!$formData instanceof ExplorerEditFormData) {
                return;
            }

            /** @var \Symfony\Component\Form\FormInterface<ExplorerEditFormData> $form */
            $form = $event->getForm();
            $event->setData($this->configureDynamicChoices($form, $formData, $locale));
        });
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'statistics',
            'data_class' => ExplorerEditFormData::class,
            'locale' => 'en',
            'csrf_protection' => false,
        ]);

        $resolver->setAllowedTypes('locale', 'string');
    }

    /**
     * @param array<string, mixed> $submitted
     *
     * @return array<string, mixed>
     */
    private function withDefaultMatrixLayout(array $submitted, ExplorerEditFormData $current): array
    {
        $columnDimension = \array_key_exists('columnDimension', $submitted)
            ? (\is_string($submitted['columnDimension']) ? $submitted['columnDimension'] : null)
            : $current->columnDimension;
        $hasColumn = \is_string($columnDimension) && self::NONE_COLUMN !== $columnDimension;
        $hadColumn = \is_string($current->columnDimension) && self::NONE_COLUMN !== $current->columnDimension;
        $submittedLayout = \array_key_exists('tableLayout', $submitted) ? $submitted['tableLayout'] : $current->tableLayout;
        if ($hasColumn && !$hadColumn && (TableLayout::Flat->value === $submittedLayout || !\is_string($submittedLayout))) {
            $submitted['tableLayout'] = TableLayout::Matrix->value;
        }

        return $submitted;
    }

    /**
     * @param array<string, mixed> $submitted
     */
    private function previewFromSubmitted(array $submitted, ExplorerEditFormData $current): ExplorerEditFormData
    {
        $base = new ExplorerEditFormData(
            scopePeriod: $current->scopePeriod,
            dataSource: \is_string($submitted['dataSource'] ?? null) ? $submitted['dataSource'] : $current->dataSource,
            rowDimension: \is_string($submitted['rowDimension'] ?? null) ? $submitted['rowDimension'] : $current->rowDimension,
            rowGrain: \array_key_exists('rowGrain', $submitted)
                ? (\is_string($submitted['rowGrain']) ? $submitted['rowGrain'] : null)
                : $current->rowGrain,
            columnDimension: \array_key_exists('columnDimension', $submitted)
                ? (\is_string($submitted['columnDimension']) ? $submitted['columnDimension'] : null)
                : $current->columnDimension,
            columnGrain: \array_key_exists('columnGrain', $submitted)
                ? (\is_string($submitted['columnGrain']) ? $submitted['columnGrain'] : null)
                : $current->columnGrain,
            metric: \is_string($submitted['metric'] ?? null) ? $submitted['metric'] : $current->metric,
            showPercentOfTotal: (bool) ($submitted['showPercentOfTotal'] ?? $current->showPercentOfTotal),
            chartType: \is_string($submitted['chartType'] ?? null) ? $submitted['chartType'] : $current->chartType,
            tableLayout: \is_string($submitted['tableLayout'] ?? null) ? $submitted['tableLayout'] : $current->tableLayout,
            chartRowLimit: \is_string($submitted['chartRowLimit'] ?? null) ? $submitted['chartRowLimit'] : $current->chartRowLimit,
            hospitalPopulation: \is_string($submitted['hospitalPopulation'] ?? null) ? $submitted['hospitalPopulation'] : $current->hospitalPopulation,
            referenceHospitals: \array_key_exists('referenceHospitals', $submitted) ? ExplorerEditFormData::normalizeReferenceHospitals($submitted['referenceHospitals']) : $current->referenceHospitals,
            additionalTableMetrics: \array_key_exists('additionalTableMetrics', $submitted)
                ? array_values(array_filter(
                    \is_array($submitted['additionalTableMetrics']) ? $submitted['additionalTableMetrics'] : [],
                    static fn (mixed $value): bool => \is_string($value) && '' !== $value,
                ))
                : $current->additionalTableMetrics,
            filterDepartmentId: $current->filterDepartmentId,
            filterSpecialityId: $current->filterSpecialityId,
            filterUrgency: $current->filterUrgency,
            filterTransportType: $current->filterTransportType,
            filterGender: $current->filterGender,
            filterAgeGroup: $current->filterAgeGroup,
            filterResus: $current->filterResus,
            filterCpr: $current->filterCpr,
            filterVentilation: $current->filterVentilation,
            filterAssignmentId: $current->filterAssignmentId,
            filterIndicationId: $current->filterIndicationId,
            filterSecondaryIndicationId: $current->filterSecondaryIndicationId,
            filterIndicationGroupId: $current->filterIndicationGroupId,
            pluginFilters: $current->pluginFilters,
        );

        return $this->filterFieldMapper->mergeSubmittedFilters($base, $submitted);
    }

    /**
     * @param \Symfony\Component\Form\FormInterface<ExplorerEditFormData> $form
     */
    private function configureDynamicChoices(
        \Symfony\Component\Form\FormInterface $form,
        ExplorerEditFormData $formData,
        string $locale,
    ): ExplorerEditFormData {
        $user = $this->security->getUser();
        $filter = $this->statisticsFilterFactory->createFromInput(
            $this->filterInputFactory->fromSideFormData($formData->scopePeriod),
            $user instanceof User ? $user : null,
        );
        $dataSourceKey = AnalysisDataSourceKey::tryFrom($formData->dataSource) ?? AnalysisDataSourceKey::Allocations;
        $capabilities = $this->capabilitiesRegistry->capabilitiesFor(
            $dataSourceKey,
            $user instanceof User ? $user : null,
            $filter,
        );

        $rowAxis = $this->axisResolver->resolveFromStrings(
            $formData->rowDimension,
            $formData->rowGrain,
            $capabilities,
            $filter->period,
        );
        if (!$rowAxis->isTemporalPrimary()
            && AnalysisDimensionGrain::Total->value !== $formData->rowGrain
        ) {
            $formData = $this->rebuildFormData($formData, [
                'rowGrain' => AnalysisDimensionGrain::Total->value,
            ]);
        }
        // Reference comparison (#1346): only candidates of this scope, at most as many as the scope allows; while it is
        // on, the comparison takes the series slot and the column axis is cleared.
        $referenceCandidates = $this->referenceComparisonPolicy->candidates($dataSourceKey, $filter, $user instanceof User ? $user : null);
        $references = $referenceCandidates->restrict($formData->referenceHospitals);
        if ($references !== $formData->referenceHospitals) {
            $formData = $this->rebuildFormData($formData, ['referenceHospitals' => $references]);
        }
        if ([] !== $references && null !== $formData->columnDimension && self::NONE_COLUMN !== $formData->columnDimension) {
            $formData = $this->rebuildFormData($formData, ['columnDimension' => self::NONE_COLUMN, 'columnGrain' => self::NONE_COLUMN]);
        }

        $formData = $this->withResolvedColumnGrain($formData, $rowAxis, $capabilities);
        $columnAxis = $this->resolveColumnAxis($formData, $rowAxis, $capabilities, $filter->period);
        $compareChoiceBlocked = $this->compareChoiceBlocked($dataSourceKey, $rowAxis, $columnAxis);
        if ($compareChoiceBlocked && ExplorerHospitalPopulationMode::Compare->value === $formData->hospitalPopulation) {
            $formData = $this->rebuildFormData($formData, [
                'hospitalPopulation' => ExplorerHospitalPopulationMode::Participating->value,
            ]);
        }
        $metric = $capabilities->metricForChoice($formData->metric) ?? AnalysisMetricKey::defaultFor($dataSourceKey);
        $previewConfig = $this->previewFactory->fromFormData($capabilities, $rowAxis, $columnAxis, $metric, $formData);
        $compatibleMetrics = array_values(array_filter(
            $this->metricCapabilityPolicy->metricsForConfig($previewConfig),
            static fn (AnalysisMetricKey $key): bool => !$key->isShareDisplay(),
        ));
        $isDistributionProfile = $metric->isDistributionProfile();
        $additionalMetricChoices = $isDistributionProfile
            ? []
            : array_values(array_filter(
                $compatibleMetrics,
                static fn (AnalysisMetricKey $key): bool => $key !== $metric,
            ));

        $form->add('rowDimension', PreTranslatedChoiceType::class, [
            'label' => 'stats.analysis_explorer.edit.row_dimension',
            'help' => 'stats.analysis_explorer.edit.row_dimension_help',
            'choices' => $this->editChoicePresenter->groupedDimensionChoices(
                $capabilities->dimensions,
                $capabilities,
                $locale,
            ),
        ]);

        $form->add('rowGrain', PreTranslatedChoiceType::class, [
            'label' => $rowAxis->isTemporalPrimary()
                ? 'stats.analysis_explorer.edit.time_grain'
                : 'stats.analysis_explorer.edit.group_by',
            'help' => $rowAxis->isTemporalPrimary()
                ? 'stats.analysis_explorer.edit.row_grain_time_help'
                : 'stats.analysis_explorer.edit.row_grain_breakdown_help',
            'choices' => $this->grainChoices($rowAxis->dimensionKey, $capabilities, true),
        ]);

        $form->add('columnDimension', PreTranslatedChoiceType::class, [
            'label' => 'stats.analysis_explorer.edit.column_dimension',
            'choices' => $this->columnDimensionChoices($rowAxis, $capabilities, $dataSourceKey, $locale),
            'disabled' => [] !== $references,
            'help' => [] !== $references
                ? 'stats.analysis_explorer.edit.column_dimension_reference_help'
                : 'stats.analysis_explorer.edit.column_dimension_help',
        ]);

        // The comparison is an opt-in extra: the switch is off unless references are set, and switching it off removes them.
        $form->add('referenceComparison', CheckboxType::class, [
            'label' => 'stats.analysis_explorer.edit.section.reference_comparison',
            'mapped' => false,
            'required' => false,
            'data' => [] !== $references,
            'disabled' => !$referenceCandidates->isAvailable(),
            'help' => 'stats.analysis_explorer.edit.reference_hospitals_help',
            'help_translation_parameters' => [
                'count' => \count($referenceCandidates->names),
                'max' => min($referenceCandidates->maxReferences, \count($referenceCandidates->names)),
            ],
        ]);

        $form->add('referenceHospitals', PreTranslatedChoiceType::class, [
            'label' => 'stats.analysis_explorer.edit.reference_hospitals',
            'choices' => array_flip($referenceCandidates->names),
            'multiple' => true,
            'expanded' => true,
            'required' => false,
            'disabled' => !$referenceCandidates->isAvailable(),
            'attr' => ['data-testid' => 'stats-analysis-explorer-reference-hospitals'],
        ]);

        $columnGrainChoices = [];
        $showColumnGrain = false;
        if ($columnAxis instanceof AnalysisAxisRef && $this->columnGrainResolver->affectsQuery($columnAxis->dimensionKey)) {
            $showColumnGrain = true;
            $columnGrainChoices = $this->grainChoices($columnAxis->dimensionKey, $capabilities, true);
        }

        $form->add('columnGrain', PreTranslatedChoiceType::class, [
            'label' => 'stats.analysis_explorer.edit.column_grain',
            'help' => 'stats.analysis_explorer.edit.column_grain_help',
            'choices' => $columnGrainChoices,
            'disabled' => !$showColumnGrain,
        ]);

        $groupedMetricChoices = $this->editChoicePresenter->groupedMetricChoices(
            $compatibleMetrics,
            $dataSourceKey,
            $locale,
            $capabilities->measureGroups,
        );

        $form->add('metric', PreTranslatedChoiceType::class, [
            'label' => 'stats.analysis_explorer.edit.chart_metric',
            'help' => 'stats.analysis_explorer.edit.chart_metric_help',
            'choices' => $groupedMetricChoices,
        ]);

        $form->add('showPercentOfTotal', CheckboxType::class, [
            'label' => 'stats.analysis_explorer.edit.show_percent_of_total',
            'help' => 'stats.analysis_explorer.edit.show_percent_of_total_help',
            'required' => false,
            'disabled' => $isDistributionProfile || !$this->metricCapabilityPolicy->canShowPercentOfTotal($previewConfig),
        ]);

        $groupedAdditionalMetricChoices = $this->editChoicePresenter->groupedMetricChoices(
            $additionalMetricChoices,
            $dataSourceKey,
            $locale,
        );

        $form->add('additionalTableMetrics', ExplorerAdditionalTableMetricsType::class, [
            'label' => 'stats.analysis_explorer.edit.additional_table_metrics',
            'help' => 'stats.analysis_explorer.edit.additional_table_metrics_help',
            'choices' => $this->flattenGroupedChoices($groupedAdditionalMetricChoices),
            'explorer_metric_groups' => $groupedAdditionalMetricChoices,
            'disabled' => $isDistributionProfile || AnalysisDataSourceKey::Hospitals !== $dataSourceKey || [] === $additionalMetricChoices,
        ]);

        $allowedChartTypes = $capabilities->chartTypesFor($previewConfig);
        $chartType = $isDistributionProfile
            ? ChartPresentationType::BoxPlot
            : (ChartPresentationType::tryFrom($formData->chartType) ?? $capabilities->defaultChartTypeFor($previewConfig));
        if (!\in_array($chartType, $allowedChartTypes, true)) {
            $chartType = $capabilities->defaultChartTypeFor($previewConfig);
            $formData = $this->rebuildFormData($formData, [
                'chartType' => $chartType->value,
                'additionalTableMetrics' => $isDistributionProfile ? [] : $formData->additionalTableMetrics,
            ]);
        } elseif ($isDistributionProfile) {
            $formData = $this->rebuildFormData($formData, [
                'showPercentOfTotal' => false,
                'chartType' => ChartPresentationType::BoxPlot->value,
                'additionalTableMetrics' => [],
            ]);
        }

        $form->add('chartType', PreTranslatedChoiceType::class, [
            'label' => 'stats.analysis_explorer.edit.chart_type',
            'choices' => $this->chartTypeChoices($allowedChartTypes),
            'disabled' => $isDistributionProfile,
        ]);

        $showMetricsAsRows = [] !== array_values(array_filter(
            $formData->additionalTableMetrics,
            static fn (string $value): bool => '' !== $value,
        ));
        if (!$showMetricsAsRows && TableLayout::MatrixMetricsAsRows->value === $formData->tableLayout) {
            $formData = $this->rebuildFormData($formData, [
                'tableLayout' => $columnAxis instanceof AnalysisAxisRef
                    ? TableLayout::Matrix->value
                    : TableLayout::Flat->value,
            ]);
        }

        $form->add('tableLayout', PreTranslatedChoiceType::class, [
            'label' => 'stats.analysis_explorer.edit.table_layout',
            'help' => 'stats.analysis_explorer.edit.table_layout_help',
            'choices' => $this->tableLayoutChoices($showMetricsAsRows),
            'disabled' => !$columnAxis instanceof AnalysisAxisRef,
        ]);

        $form->add('chartRowLimit', PreTranslatedChoiceType::class, [
            'label' => 'stats.generic_analysis.table.row_limit_label',
            'choices' => $this->chartRowLimitChoices(),
            'disabled' => $rowAxis->isTemporalPrimary(),
        ]);

        $form->add('hospitalPopulation', PreTranslatedChoiceType::class, [
            'label' => 'stats.analysis_explorer.edit.hospital_population',
            'help' => $compareChoiceBlocked
                ? null
                : 'stats.analysis_explorer.edit.hospital_population_help',
            'choices' => $this->hospitalPopulationChoices(),
            'choice_attr' => static function (mixed $choice, string $key, mixed $value) use ($compareChoiceBlocked): array {
                if ($compareChoiceBlocked && ExplorerHospitalPopulationMode::Compare->value === (string) $value) {
                    return ['disabled' => true];
                }

                return [];
            },
            'disabled' => AnalysisDataSourceKey::Hospitals !== $dataSourceKey,
        ]);

        $this->configureFilterFields($form, $rowAxis, $columnAxis, $dataSourceKey);
        $form->add('pluginFilters', ExplorerPluginFiltersType::class, [
            'capabilities' => $capabilities,
            'axis_keys' => array_values(array_filter([$rowAxis->toRegistryKey(), $columnAxis?->toRegistryKey()])),
            'locale' => $locale,
        ]);

        return $formData;
    }

    /**
     * @param \Symfony\Component\Form\FormInterface<ExplorerEditFormData> $form
     */
    private function configureFilterFields(
        \Symfony\Component\Form\FormInterface $form,
        AnalysisAxisRef $rowAxis,
        ?AnalysisAxisRef $columnAxis,
        AnalysisDataSourceKey $dataSourceKey,
    ): void {
        $disabled = AnalysisDataSourceKey::Allocations !== $dataSourceKey;
        $axisKeys = array_filter([
            $rowAxis->toRegistryKey(),
            $columnAxis?->toRegistryKey(),
        ]);
        $isAxis = static fn (string $key): bool => \in_array($key, $axisKeys, true);
        $booleanChoices = [
            $this->translator->trans('label.yes', [], 'messages') => 1,
            $this->translator->trans('label.no', [], 'messages') => 0,
        ];

        $form->add('filterDepartmentId', PreTranslatedChoiceType::class, $this->messagesField([
            'label' => 'label.department',
            'choices' => $this->flipChoices($this->filterChoiceProvider->departmentChoices()),
            'required' => false,
            'placeholder' => 'label.all_departments',
            'disabled' => $disabled || $isAxis('department'),
        ]));
        $form->add('filterSpecialityId', PreTranslatedChoiceType::class, $this->messagesField([
            'label' => 'label.speciality',
            'choices' => $this->flipChoices($this->filterChoiceProvider->specialityChoices()),
            'required' => false,
            'placeholder' => 'label.all_specialities',
            'disabled' => $disabled || $isAxis('speciality'),
        ]));
        $form->add('filterUrgency', PreTranslatedChoiceType::class, $this->messagesField([
            'label' => 'label.urgency',
            'choices' => $this->flipChoices($this->filterChoiceProvider->urgencyChoices()),
            'required' => false,
            'placeholder' => 'label.all_urgencies',
            'disabled' => $disabled || $isAxis('urgency'),
        ]));
        $form->add('filterTransportType', PreTranslatedChoiceType::class, $this->messagesField([
            'label' => 'label.transport_type',
            'choices' => $this->flipChoices($this->filterChoiceProvider->transportTypeChoices()),
            'required' => false,
            'placeholder' => 'label.all_transport_types',
            'disabled' => $disabled || $isAxis('transport_type'),
        ]));
        $form->add('filterGender', PreTranslatedChoiceType::class, $this->messagesField([
            'label' => 'label.gender',
            'choices' => $this->flipChoices($this->filterChoiceProvider->genderChoices()),
            'required' => false,
            'placeholder' => 'label.all_genders',
            'disabled' => $disabled || $isAxis('gender'),
        ]));
        $form->add('filterAgeGroup', PreTranslatedChoiceType::class, $this->messagesField([
            'label' => 'label.age_group',
            'choices' => $this->flipChoices($this->filterChoiceProvider->ageGroupChoices()),
            'required' => false,
            'placeholder' => 'label.all_age_groups',
            'help' => 'stats.filter.age_group.missing_age_hint',
            'disabled' => $disabled || $isAxis('age_group'),
        ]));
        $form->add('filterResus', PreTranslatedChoiceType::class, $this->messagesField([
            'label' => 'label.requires_resus',
            'choices' => $booleanChoices,
            'required' => false,
            'placeholder' => 'label.all',
            'disabled' => $disabled || $isAxis('resus'),
        ]));
        $form->add('filterCpr', PreTranslatedChoiceType::class, $this->messagesField([
            'label' => 'label.is_cpr',
            'choices' => $booleanChoices,
            'required' => false,
            'placeholder' => 'label.all',
            'disabled' => $disabled || $isAxis('cpr'),
        ]));
        $form->add('filterVentilation', PreTranslatedChoiceType::class, $this->messagesField([
            'label' => 'label.is_ventilated',
            'choices' => $booleanChoices,
            'required' => false,
            'placeholder' => 'label.all',
            'disabled' => $disabled || $isAxis('ventilation'),
        ]));
        $form->add('filterAssignmentId', PreTranslatedChoiceType::class, $this->messagesField([
            'label' => 'label.assignment',
            'choices' => $this->flipChoices($this->filterChoiceProvider->assignmentChoices()),
            'required' => false,
            'placeholder' => 'label.all_assignments',
            'disabled' => $disabled || $isAxis('assignment'),
        ]));
        $form->add('filterIndicationId', PreTranslatedChoiceType::class, $this->messagesField([
            'label' => 'label.indication',
            'choices' => $this->flipChoices($this->filterChoiceProvider->indicationChoices()),
            'required' => false,
            'placeholder' => 'label.all_indications',
            'disabled' => $disabled || $isAxis('indication'),
        ]));
        $form->add('filterSecondaryIndicationId', PreTranslatedChoiceType::class, $this->messagesField([
            'label' => 'label.secondary_indication',
            'choices' => $this->flipChoices($this->filterChoiceProvider->indicationChoices()),
            'required' => false,
            'placeholder' => 'label.all_secondary_indications',
            'disabled' => $disabled || $isAxis('secondary_indication'),
        ]));
        $form->add('filterIndicationGroupId', PreTranslatedChoiceType::class, $this->messagesField([
            'label' => 'label.indication_group',
            'choices' => $this->flipChoices($this->filterChoiceProvider->indicationGroupChoices()),
            'required' => false,
            'placeholder' => 'label.all_indication_groups',
            'disabled' => $disabled || $isAxis('indication'),
        ]));
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function messagesField(array $options): array
    {
        if (isset($options['help']) && \is_string($options['help'])) {
            $options['help'] = $this->translator->trans($options['help'], [], 'statistics');
        }

        return array_merge($options, [
            'translation_domain' => 'messages',
            'choice_translation_domain' => false,
        ]);
    }

    /**
     * @param array<int|string, string> $valueToLabel
     *
     * @return array<string, int|string>
     */
    private function flipChoices(array $valueToLabel): array
    {
        $choices = [];
        foreach ($valueToLabel as $value => $label) {
            $choices[$label] = $value;
        }

        return $choices;
    }

    private function compareChoiceBlocked(
        AnalysisDataSourceKey $dataSourceKey,
        AnalysisAxisRef $rowAxis,
        ?AnalysisAxisRef $columnAxis,
    ): bool {
        if (AnalysisDataSourceKey::Hospitals !== $dataSourceKey || !$columnAxis instanceof AnalysisAxisRef) {
            return false;
        }

        return AnalysisDimensionKey::HospitalPopulationGroup->value !== $rowAxis->dimensionKey
            && AnalysisDimensionKey::HospitalPopulationGroup->value !== $columnAxis->dimensionKey;
    }

    /**
     * @return array<string, string>
     */
    private function hospitalPopulationChoices(): array
    {
        $choices = [];
        foreach (ExplorerHospitalPopulationMode::cases() as $mode) {
            $choices[$this->translator->trans($mode->labelTranslationKey(), [], 'statistics')] = $mode->value;
        }

        return $choices;
    }

    private function withResolvedColumnGrain(
        ExplorerEditFormData $formData,
        AnalysisAxisRef $rowAxis,
        \App\Statistics\AnalysisExplorer\Domain\DataSourceCapabilities $capabilities,
    ): ExplorerEditFormData {
        if (null === $formData->columnDimension || self::NONE_COLUMN === $formData->columnDimension) {
            return $formData;
        }

        $columnDimension = $formData->columnDimension;
        if (!\in_array($columnDimension, $capabilities->dimensions, true)) {
            return $formData;
        }

        $submittedColumnGrain = \is_string($formData->columnGrain)
            ? AnalysisDimensionGrain::tryFrom($formData->columnGrain)
            : null;
        $resolvedColumnGrain = $this->columnGrainResolver->resolve(
            $rowAxis,
            $columnDimension,
            $submittedColumnGrain,
            $capabilities,
        );

        if ($formData->columnGrain === $resolvedColumnGrain->value) {
            return $formData;
        }

        return $this->rebuildFormData($formData, ['columnGrain' => $resolvedColumnGrain->value]);
    }

    private function resolveColumnAxis(
        ExplorerEditFormData $formData,
        AnalysisAxisRef $rowAxis,
        \App\Statistics\AnalysisExplorer\Domain\DataSourceCapabilities $capabilities,
        \App\Statistics\Application\DTO\StatisticsFilterPeriod $period,
    ): ?AnalysisAxisRef {
        if (null === $formData->columnDimension || self::NONE_COLUMN === $formData->columnDimension) {
            return null;
        }

        $candidate = $this->axisResolver->resolveFromStrings(
            $formData->columnDimension,
            $formData->columnGrain,
            $capabilities,
            $period,
        );

        if (!$capabilities->supportsColumnAxis($rowAxis, $candidate)) {
            return null;
        }

        return $candidate;
    }

    /**
     * @return array<string, array<string, string>|string>
     */
    private function columnDimensionChoices(
        AnalysisAxisRef $rowAxis,
        \App\Statistics\AnalysisExplorer\Domain\DataSourceCapabilities $capabilities,
        AnalysisDataSourceKey $dataSourceKey,
        string $locale,
    ): array {
        return array_merge(
            [
                $this->translator->trans('stats.analysis_explorer.edit.columns_none', [], 'statistics') => self::NONE_COLUMN,
            ],
            $this->editChoicePresenter->groupedDimensionChoices(
                $capabilities->columnDimensionsFor($rowAxis),
                $capabilities,
                $locale,
            ),
        );
    }

    /**
     * @param array<string, array<string, string>> $groupedChoices
     *
     * @return array<string, string>
     */
    private function flattenGroupedChoices(array $groupedChoices): array
    {
        $flat = [];
        foreach ($groupedChoices as $choices) {
            foreach ($choices as $label => $value) {
                $flat[$label] = $value;
            }
        }

        return $flat;
    }

    /**
     * @param list<ChartPresentationType> $chartTypes
     *
     * @return array<string, string>
     */
    private function chartTypeChoices(array $chartTypes): array
    {
        $choices = [];
        foreach ($chartTypes as $chartType) {
            $choices[$this->translator->trans('stats.analysis_explorer.chart.'.$chartType->value, [], 'statistics')] = $chartType->value;
        }

        return $choices;
    }

    /**
     * @return array<string, string>
     */
    private function grainChoices(
        string $dimension,
        \App\Statistics\AnalysisExplorer\Domain\DataSourceCapabilities $capabilities,
        bool $includeAllAllocations = false,
    ): array {
        $choices = [];
        foreach ($capabilities->timeGrainsFor($dimension) as $grain) {
            $labelKey = match ($grain) {
                AnalysisDimensionGrain::Total => 'stats.analysis_explorer.grain.total',
                AnalysisDimensionGrain::Year => 'stats.analysis_explorer.dimension.year',
                AnalysisDimensionGrain::Quarter => 'stats.analysis_explorer.dimension.quarter',
                AnalysisDimensionGrain::Week => 'stats.analysis_explorer.dimension.week',
                AnalysisDimensionGrain::Day => 'stats.analysis_explorer.dimension.day',
                default => 'stats.analysis_explorer.dimension.month',
            };
            $choices[$this->translator->trans($labelKey, [], 'statistics')] = $grain->value;
        }

        if ($includeAllAllocations && AnalysisDimensionKey::Time->value === $dimension) {
            $choices[$this->translator->trans('stats.analysis_explorer.grain.all_allocations', [], 'statistics')] = AnalysisDimensionGrain::Total->value;
        }

        return $choices;
    }

    /**
     * @return array<string, string>
     */
    private function tableLayoutChoices(bool $includeMetricsAsRows): array
    {
        $choices = [
            $this->translator->trans('stats.analysis_explorer.table_layout.flat', [], 'statistics') => TableLayout::Flat->value,
            $this->translator->trans('stats.analysis_explorer.table_layout.matrix', [], 'statistics') => TableLayout::Matrix->value,
        ];
        if ($includeMetricsAsRows) {
            $choices[$this->translator->trans('stats.analysis_explorer.table_layout.matrix_metrics_as_rows', [], 'statistics')] = TableLayout::MatrixMetricsAsRows->value;
        }

        return $choices;
    }

    /**
     * @return array<string, string>
     */
    private function chartRowLimitChoices(): array
    {
        return [
            $this->translator->trans('stats.generic_analysis.table.row_limit_all', [], 'statistics') => ExplorerChartRowLimit::All->value,
            $this->translator->trans('stats.generic_analysis.table.row_limit_top_5', [], 'statistics') => ExplorerChartRowLimit::Top5->value,
            $this->translator->trans('stats.generic_analysis.table.row_limit_top_10', [], 'statistics') => ExplorerChartRowLimit::Top10->value,
        ];
    }

    /**
     * Switching the reference comparison on (#1346) clears the column axis. With the case count it also preselects the
     * share within each group; averages and rates keep their display. Afterwards the user's choice stays.
     *
     * Switching it off removes the references, and with the case count also the share it preselected, so the previous
     * view comes back. A submission without the switch leaves the references as they are.
     *
     * @param array<string, mixed> $submitted
     *
     * @return array<string, mixed>
     */
    private function withComparisonDefaults(array $submitted, ExplorerEditFormData $current): array
    {
        $metric = $submitted['metric'] ?? $current->metric;
        if (\array_key_exists('referenceComparison', $submitted) && !$this->isChecked($submitted['referenceComparison'])) {
            $submitted['referenceHospitals'] = [];
            if ([] !== $current->referenceHospitals && AnalysisMetricKey::AllocationCount->value === $metric) {
                unset($submitted['showPercentOfTotal']);
            }

            return $submitted;
        }

        $submittedReferences = ExplorerEditFormData::normalizeReferenceHospitals($submitted['referenceHospitals'] ?? []);
        if ([] === $submittedReferences || [] !== $current->referenceHospitals) {
            return $submitted;
        }

        $submitted['columnDimension'] = self::NONE_COLUMN;
        if (AnalysisMetricKey::AllocationCount->value === $metric) {
            $submitted['showPercentOfTotal'] = '1';
        }

        return $submitted;
    }

    /**
     * A checkbox counts as checked when it is submitted with a value; Live Components send an unchecked one as null or false.
     */
    private function isChecked(mixed $value): bool
    {
        return null !== $value && false !== $value && '' !== $value && '0' !== $value;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function rebuildFormData(ExplorerEditFormData $source, array $overrides): ExplorerEditFormData
    {
        return new ExplorerEditFormData(
            scopePeriod: $overrides['scopePeriod'] ?? $source->scopePeriod,
            dataSource: $overrides['dataSource'] ?? $source->dataSource,
            rowDimension: $overrides['rowDimension'] ?? $source->rowDimension,
            rowGrain: \array_key_exists('rowGrain', $overrides) ? $overrides['rowGrain'] : $source->rowGrain,
            columnDimension: \array_key_exists('columnDimension', $overrides) ? $overrides['columnDimension'] : $source->columnDimension,
            columnGrain: \array_key_exists('columnGrain', $overrides) ? $overrides['columnGrain'] : $source->columnGrain,
            metric: $overrides['metric'] ?? $source->metric,
            showPercentOfTotal: $overrides['showPercentOfTotal'] ?? $source->showPercentOfTotal,
            chartType: $overrides['chartType'] ?? $source->chartType,
            tableLayout: $overrides['tableLayout'] ?? $source->tableLayout,
            chartRowLimit: $overrides['chartRowLimit'] ?? $source->chartRowLimit,
            hospitalPopulation: $overrides['hospitalPopulation'] ?? $source->hospitalPopulation,
            referenceHospitals: $overrides['referenceHospitals'] ?? $source->referenceHospitals,
            additionalTableMetrics: $overrides['additionalTableMetrics'] ?? $source->additionalTableMetrics,
            filterDepartmentId: $source->filterDepartmentId,
            filterSpecialityId: $source->filterSpecialityId,
            filterUrgency: $source->filterUrgency,
            filterTransportType: $source->filterTransportType,
            filterGender: $source->filterGender,
            filterAgeGroup: $source->filterAgeGroup,
            filterResus: $source->filterResus,
            filterCpr: $source->filterCpr,
            filterVentilation: $source->filterVentilation,
            filterAssignmentId: $source->filterAssignmentId,
            filterIndicationId: $source->filterIndicationId,
            filterSecondaryIndicationId: $source->filterSecondaryIndicationId,
            filterIndicationGroupId: $source->filterIndicationGroupId,
            pluginFilters: $source->pluginFilters,
        );
    }
}
