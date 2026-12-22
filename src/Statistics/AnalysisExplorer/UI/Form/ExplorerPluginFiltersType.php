<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\UI\Form;

use App\Statistics\AnalysisExplorer\Application\ExplorerDimensionLabel;
use App\Statistics\AnalysisExplorer\Application\ExplorerEditFormFilterFieldMapper;
use App\Statistics\AnalysisExplorer\Domain\DataSourceCapabilities;
use App\Statistics\UI\Form\PreTranslatedChoiceType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One filter per plugin dimension the capabilities offer (ADR 059); the data is an array of dimension key to bucket
 * key. The view variable `groups` lists the fields by plugin.
 *
 * @extends AbstractType<array<string, string|null>>
 */
final class ExplorerPluginFiltersType extends AbstractType
{
    public function __construct(
        private readonly ExplorerDimensionLabel $dimensionLabels,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $capabilities = $options['capabilities'];
        if (!$capabilities instanceof DataSourceCapabilities) {
            return;
        }

        /** @var string $locale */
        $locale = $options['locale'];
        foreach ($capabilities->pluginBuckets as $key => $buckets) {
            $builder->add(ExplorerEditFormFilterFieldMapper::pluginFieldName($key), PreTranslatedChoiceType::class, [
                'property_path' => '['.$key.']',
                'label' => $this->dimensionLabels->label($key, $locale),
                'choices' => array_map(strval(...), array_keys($buckets)),
                'choice_label' => fn (string $bucket): string => $buckets[$bucket]->trans($this->translator, $locale),
                'required' => false,
                'placeholder' => $this->translator->trans('label.all', [], 'messages', $locale),
                'translation_domain' => false,
                'disabled' => \in_array($key, $options['axis_keys'], true),
            ]);
        }
    }

    #[\Override]
    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        $groups = [];
        $capabilities = $options['capabilities'];
        if ($capabilities instanceof DataSourceCapabilities) {
            foreach ($capabilities->pluginGroups as $key => $label) {
                /** @var TranslatableInterface $label */
                $plugin = strstr($key, '.', true);
                $groups[$plugin]['label'] = $label->trans($this->translator, $options['locale']);
                $groups[$plugin]['fields'][] = ExplorerEditFormFilterFieldMapper::pluginFieldName($key);
            }
        }

        $view->vars['groups'] = $groups;
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'capabilities' => null,
            'axis_keys' => [],
            'locale' => 'en',
            // A filter the new scope no longer offers is still submitted once; it is ignored.
            'allow_extra_fields' => true,
        ]);
        $resolver->setAllowedTypes('capabilities', [DataSourceCapabilities::class, 'null']);
        $resolver->setAllowedTypes('axis_keys', 'string[]');
        $resolver->setAllowedTypes('locale', 'string');
    }
}
