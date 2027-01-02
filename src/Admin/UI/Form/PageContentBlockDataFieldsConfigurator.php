<?php

declare(strict_types=1);

namespace App\Admin\UI\Form;

use App\Content\Application\Contract\MediaLibraryAdminUrlProviderInterface;
use App\Content\Domain\Entity\Media;
use App\Content\Domain\Enum\MediaType;
use App\Content\Domain\Enum\PageContentBlockType;
use App\Content\Domain\Enum\PageKeyFigure;
use App\Content\Infrastructure\Repository\MediaRepository;
use App\Statistics\AnalysisExplorer\Application\PublicAnalysis\PublicAnalysisViewChoice;
use App\Statistics\AnalysisExplorer\Application\PublicAnalysis\PublicAnalysisViewChoices;
use App\User\Domain\Entity\User;
use EasyCorp\Bundle\EasyAdminBundle\Form\Type\TextEditorType;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds type-specific fields inside a page content block "data" sub-form.
 */
final readonly class PageContentBlockDataFieldsConfigurator
{
    /** @var list<string> */
    private const array DATA_FIELD_NAMES = [
        'html', 'src', 'alt', 'caption', 'headline', 'buttonLabel', 'buttonUrl',
        'mediaId', 'linkType', 'openInNewTab', 'text',
        'level', 'align', 'spacingBefore', 'spacingAfter',
        'variant', 'title', 'iconMode', 'icon',
        'size', 'float',
        'items', 'numbered',
        'secondaryButtonLabel', 'secondaryButtonUrl',
        'layout', 'mediaPosition', 'media',
        'viewId',
        ...PageKeyFigure::FIELDS,
    ];

    public function __construct(
        private MediaRepository $mediaRepository,
        private MediaLibraryAdminUrlProviderInterface $mediaLibraryAdminUrlProvider,
        private TranslatorInterface $translator,
        private PublicAnalysisViewChoices $publicAnalysisViewChoices,
        private Security $security,
    ) {
    }

    /**
     * @param FormInterface<array<string, mixed>> $dataForm
     */
    public function replaceFieldsForType(FormInterface $dataForm, ?string $type): void
    {
        foreach (self::DATA_FIELD_NAMES as $fieldName) {
            if ($dataForm->has($fieldName)) {
                $dataForm->remove($fieldName);
            }
        }

        match ($type) {
            PageContentBlockType::Image->value => $this->addImageFields($dataForm),
            PageContentBlockType::Cta->value => $this->addCtaFields($dataForm),
            PageContentBlockType::Quote->value => $this->addQuoteFields($dataForm),
            PageContentBlockType::Headline->value => $this->addHeadlineFields($dataForm),
            PageContentBlockType::Highlight->value => $this->addHighlightFields($dataForm),
            PageContentBlockType::Accordion->value => $this->addAccordionFields($dataForm),
            PageContentBlockType::Cards->value => $this->addCardsFields($dataForm),
            PageContentBlockType::ChildPages->value => $this->addChildPagesFields($dataForm),
            PageContentBlockType::ReadMore->value => $this->addReadMoreFields($dataForm),
            PageContentBlockType::Hero->value => $this->addHeroFields($dataForm),
            PageContentBlockType::KeyFigures->value => $this->addKeyFiguresFields($dataForm),
            PageContentBlockType::Features->value => $this->addFeaturesFields($dataForm),
            PageContentBlockType::Statistic->value => $this->addStatisticFields($dataForm),
            PageContentBlockType::Plugins->value => $this->addPluginsFields($dataForm),
            // Help blocks (#596) and the board members block have no settings; their content comes from the help
            // tree or the user accounts.
            PageContentBlockType::HelpSearch->value, PageContentBlockType::HelpTopics->value,
            PageContentBlockType::BoardMembers->value => null,
            default => $this->addRichtextFields($dataForm),
        };
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function hydrateMediaReference(array $data): array
    {
        if (is_array($data['media'] ?? null)) {
            $data['media'] = array_map(
                fn (mixed $image): mixed => is_array($image) ? $this->hydrateMediaReference($image) : $image,
                $data['media'],
            );
        }

        if (!array_key_exists('mediaId', $data) || $data['mediaId'] instanceof Media) {
            return $data;
        }

        // The media fields are entity choices: anything but a Media entity (an empty selection kept in a draft, an id
        // of a deleted file) has to become "no selection", otherwise the form cannot be rendered.
        $mediaId = $data['mediaId'];
        $media = is_int($mediaId) || (is_string($mediaId) && ctype_digit($mediaId))
            ? $this->mediaRepository->find((int) $mediaId)
            : null;
        $data['mediaId'] = $media instanceof Media ? $media : null;

        return $data;
    }

    /**
     * @param FormInterface<array<string, mixed>> $dataForm
     */
    private function addRichtextFields(FormInterface $dataForm): void
    {
        $dataForm->add('html', TextEditorType::class, [
            'label' => 'label.html',
            'required' => true,
            'attr' => ['rows' => 20],
            'help' => 'help.page.richtext_allowed_tags',
        ]);
    }

    /**
     * @param FormInterface<array<string, mixed>> $dataForm
     */
    private function addImageFields(FormInterface $dataForm): void
    {
        $mediaLibraryUrl = $this->mediaLibraryAdminUrlProvider->getIndexUrl();

        $dataForm
            ->add('mediaId', EntityType::class, [
                'class' => Media::class,
                'label' => 'label.media_image',
                'required' => false,
                'choice_label' => static fn (Media $media): string => (string) $media,
                'query_builder' => fn (): \Doctrine\ORM\QueryBuilder => $this->mediaRepository->createQueryBuilder('m')
                    ->andWhere('m.type = :type')
                    ->setParameter('type', MediaType::IMAGE)
                    ->orderBy('m.createdAt', \SortDirection::Descending),
                'help' => $this->translator->trans('help.page.image_media', [], 'content')
                    .sprintf(
                        ' <a href="%s" target="_blank" rel="noopener">%s</a>.',
                        htmlspecialchars($mediaLibraryUrl, ENT_QUOTES | ENT_HTML5),
                        $this->translator->trans('label.media_library', [], 'content'),
                    ),
                'help_html' => true,
            ])
            ->add('src', TextType::class, [
                'label' => 'label.image_url',
                'required' => false,
                'help' => 'help.page.image_url_legacy',
            ])
            ->add('alt', TextType::class, [
                'label' => 'label.image_alt',
                'required' => true,
            ])
            ->add('caption', TextType::class, [
                'label' => 'label.image_caption',
                'required' => false,
            ])
            ->add('size', ChoiceType::class, [
                'label' => 'label.image_size',
                'choices' => [
                    'label.image_size.auto' => 'auto',
                    'label.image_size.sm' => 'sm',
                    'label.image_size.md' => 'md',
                    'label.image_size.lg' => 'lg',
                ],
                'empty_data' => 'auto',
                'help' => 'help.page.image_size',
            ])
            ->add('float', ChoiceType::class, [
                'label' => 'label.image_float',
                'choices' => [
                    'label.image_float.none' => 'none',
                    'label.image_float.left' => 'left',
                    'label.image_float.right' => 'right',
                ],
                'empty_data' => 'none',
                'help' => 'help.page.image_float',
            ])
        ;
    }

    /**
     * @param FormInterface<array<string, mixed>> $dataForm
     */
    private function addCtaFields(FormInterface $dataForm): void
    {
        $dataForm
            ->add('headline', TextType::class, [
                'label' => 'label.headline',
                'required' => true,
            ])
            ->add('buttonLabel', TextType::class, [
                'label' => 'label.button_label',
                'required' => true,
            ])
            ->add('linkType', ChoiceType::class, [
                'label' => 'label.cta_link_type',
                'choices' => [
                    'label.cta_link_type.url' => 'url',
                    'label.cta_link_type.media' => 'media',
                ],
                'empty_data' => 'url',
            ])
            ->add('buttonUrl', TextType::class, [
                'label' => 'label.button_url',
                'required' => false,
                'help' => 'help.page.cta_button_url',
            ])
            ->add('mediaId', EntityType::class, [
                'class' => Media::class,
                'label' => 'label.media_pdf',
                'required' => false,
                'choice_label' => static fn (Media $media): string => (string) $media,
                'query_builder' => fn (): \Doctrine\ORM\QueryBuilder => $this->mediaRepository->createQueryBuilder('m')
                    ->andWhere('m.type = :type')
                    ->setParameter('type', MediaType::PDF)
                    ->orderBy('m.createdAt', \SortDirection::Descending),
                'help' => 'help.page.cta_media_pdf',
            ])
            ->add('openInNewTab', CheckboxType::class, [
                'label' => 'label.open_in_new_tab',
                'required' => false,
            ])
        ;
    }

    /**
     * @param FormInterface<array<string, mixed>> $dataForm
     */
    private function addQuoteFields(FormInterface $dataForm): void
    {
        $dataForm->add('text', TextareaType::class, [
            'label' => 'label.quote_text',
            'required' => true,
            'attr' => ['rows' => 4],
        ]);
    }

    /**
     * @param FormInterface<array<string, mixed>> $dataForm
     */
    private function addHeadlineFields(FormInterface $dataForm): void
    {
        $dataForm
            ->add('text', TextType::class, [
                'label' => 'label.headline_text',
                'required' => true,
            ])
            ->add('level', ChoiceType::class, [
                'label' => 'label.headline_level',
                'choices' => [
                    'label.headline_level.h2' => 'h2',
                    'label.headline_level.h3' => 'h3',
                    'label.headline_level.h4' => 'h4',
                ],
                'empty_data' => 'h2',
                'help' => 'help.page.headline_level',
            ])
            ->add('align', ChoiceType::class, [
                'label' => 'label.headline_align',
                'choices' => [
                    'label.headline_align.left' => 'left',
                    'label.headline_align.center' => 'center',
                    'label.headline_align.right' => 'right',
                ],
                'empty_data' => 'left',
            ])
            ->add('spacingBefore', ChoiceType::class, [
                'label' => 'label.headline_spacing_before',
                'choices' => [
                    'label.spacing.none' => 'none',
                    'label.spacing.sm' => 'sm',
                    'label.spacing.md' => 'md',
                    'label.spacing.lg' => 'lg',
                ],
                'empty_data' => 'none',
            ])
            ->add('spacingAfter', ChoiceType::class, [
                'label' => 'label.headline_spacing_after',
                'choices' => [
                    'label.spacing.none' => 'none',
                    'label.spacing.sm' => 'sm',
                    'label.spacing.md' => 'md',
                    'label.spacing.lg' => 'lg',
                ],
                'empty_data' => 'md',
            ])
        ;
    }

    /**
     * @param FormInterface<array<string, mixed>> $dataForm
     */
    private function addHighlightFields(FormInterface $dataForm): void
    {
        $dataForm
            ->add('variant', ChoiceType::class, [
                'label' => 'label.highlight_variant',
                'choices' => [
                    'label.highlight_variant.info' => 'info',
                    'label.highlight_variant.success' => 'success',
                    'label.highlight_variant.warning' => 'warning',
                    'label.highlight_variant.danger' => 'danger',
                    'label.highlight_variant.note' => 'note',
                ],
                'empty_data' => 'info',
            ])
            ->add('title', TextType::class, [
                'label' => 'label.highlight_title',
                'required' => false,
            ])
            ->add('html', TextEditorType::class, [
                'label' => 'label.html',
                'required' => true,
                'attr' => ['rows' => 10],
                'help' => 'help.page.richtext_allowed_tags',
            ])
            ->add('iconMode', ChoiceType::class, [
                'label' => 'label.highlight_icon_mode',
                'choices' => [
                    'label.highlight_icon_mode.auto' => 'auto',
                    'label.highlight_icon_mode.custom' => 'custom',
                    'label.highlight_icon_mode.none' => 'none',
                ],
                'empty_data' => 'auto',
            ])
            ->add('icon', ContentIconType::class, [
                'label' => 'label.highlight_icon',
                'required' => false,
                'help' => 'help.page.highlight_icon',
            ])
        ;
    }

    /**
     * @param FormInterface<array<string, mixed>> $dataForm
     */
    private function addAccordionFields(FormInterface $dataForm): void
    {
        $dataForm->add('items', CollectionType::class, [
            'label' => 'label.accordion_items',
            'entry_type' => PageContentAccordionItemType::class,
            'allow_add' => true,
            'allow_delete' => true,
            'by_reference' => false,
            'prototype' => true,
            'required' => true,
        ]);
    }

    /**
     * @param FormInterface<array<string, mixed>> $dataForm
     */
    private function addCardsFields(FormInterface $dataForm): void
    {
        $dataForm->add('items', CollectionType::class, [
            'label' => 'label.cards_items',
            'entry_type' => PageContentCardItemType::class,
            'allow_add' => true,
            'allow_delete' => true,
            'by_reference' => false,
            'prototype' => true,
            'required' => true,
            'help' => 'help.page.cards_items',
        ]);
    }

    /**
     * @param FormInterface<array<string, mixed>> $dataForm
     */
    private function addPluginsFields(FormInterface $dataForm): void
    {
        $dataForm->add('items', CollectionType::class, [
            'label' => 'label.plugins_items',
            'entry_type' => PageContentPluginItemType::class,
            'allow_add' => true,
            'allow_delete' => true,
            'by_reference' => false,
            'prototype' => true,
            'required' => true,
            'help' => 'help.page.plugins_items',
        ]);
    }

    /**
     * @param FormInterface<array<string, mixed>> $dataForm
     */
    private function addChildPagesFields(FormInterface $dataForm): void
    {
        $dataForm->add('numbered', CheckboxType::class, [
            'label' => 'label.child_pages_numbered',
            'required' => false,
            'help' => 'help.page.child_pages_numbered',
        ]);
    }

    /**
     * @param FormInterface<array<string, mixed>> $dataForm
     */
    private function addReadMoreFields(FormInterface $dataForm): void
    {
        $dataForm
            ->add('title', TextType::class, [
                'label' => 'label.read_more_title',
                'required' => false,
                'help' => 'help.page.read_more_title',
            ])
            ->add('items', CollectionType::class, [
                'label' => 'label.read_more_items',
                'entry_type' => PageContentReadMoreItemType::class,
                'allow_add' => true,
                'allow_delete' => true,
                'by_reference' => false,
                'prototype' => true,
                'required' => true,
                'help' => 'help.page.read_more_items',
            ])
        ;
    }

    /**
     * @param FormInterface<array<string, mixed>> $dataForm
     */
    private function addHeroFields(FormInterface $dataForm): void
    {
        $dataForm
            ->add('title', TextType::class, [
                'label' => 'label.hero_title',
                'required' => true,
            ])
            ->add('text', TextareaType::class, [
                'label' => 'label.hero_text',
                'required' => false,
                'attr' => ['rows' => 2],
            ])
            ->add('buttonLabel', TextType::class, [
                'label' => 'label.hero_button_label',
                'required' => false,
            ])
            ->add('buttonUrl', TextType::class, [
                'label' => 'label.hero_button_url',
                'required' => false,
                'help' => 'help.page.hero_button_url',
            ])
            ->add('secondaryButtonLabel', TextType::class, [
                'label' => 'label.hero_secondary_button_label',
                'required' => false,
            ])
            ->add('secondaryButtonUrl', TextType::class, [
                'label' => 'label.hero_secondary_button_url',
                'required' => false,
            ])
        ;
    }

    /**
     * @param FormInterface<array<string, mixed>> $dataForm
     */
    private function addKeyFiguresFields(FormInterface $dataForm): void
    {
        $choices = [];
        foreach (PageKeyFigure::cases() as $figure) {
            $choices[$figure->translationKey()] = $figure->value;
        }

        foreach (PageKeyFigure::FIELDS as $index => $field) {
            $dataForm->add($field, ChoiceType::class, [
                'label' => 'label.key_figure_'.($index + 1),
                'choices' => $choices,
                'required' => false,
                'placeholder' => 'label.key_figure_none',
            ]);
        }
    }

    /**
     * @param FormInterface<array<string, mixed>> $dataForm
     */
    private function addFeaturesFields(FormInterface $dataForm): void
    {
        $dataForm
            ->add('title', TextType::class, [
                'label' => 'label.features_title',
                'required' => false,
            ])
            ->add('text', TextareaType::class, [
                'label' => 'label.features_text',
                'required' => false,
                'attr' => ['rows' => 2],
            ])
            ->add('layout', ChoiceType::class, [
                'label' => 'label.features_layout',
                'choices' => [
                    'label.features_layout.grid' => 'grid',
                    'label.features_layout.list' => 'list',
                ],
                'empty_data' => 'grid',
            ])
            ->add('items', CollectionType::class, [
                'label' => 'label.features_items',
                'entry_type' => PageContentFeatureItemType::class,
                'block_prefix' => 'page_content_features_entries',
                'allow_add' => true,
                'allow_delete' => true,
                'by_reference' => false,
                'prototype' => true,
                'required' => false,
                'help' => 'help.page.features_items',
            ])
            ->add('mediaPosition', ChoiceType::class, [
                'label' => 'label.features_media_position',
                'choices' => [
                    'label.features_media_position.right' => 'right',
                    'label.features_media_position.left' => 'left',
                ],
                'empty_data' => 'right',
                'help' => 'help.page.features_media_position',
            ])
            ->add('media', CollectionType::class, [
                'label' => 'label.features_media',
                'entry_type' => PageContentFeatureMediaType::class,
                'block_prefix' => 'page_content_features_images',
                'allow_add' => true,
                'allow_delete' => true,
                'by_reference' => false,
                'prototype' => true,
                'required' => false,
                'help' => 'help.page.features_media',
            ])
        ;
    }

    /**
     * @param FormInterface<array<string, mixed>> $dataForm
     */
    private function addStatisticFields(FormInterface $dataForm): void
    {
        $user = $this->security->getUser();
        $views = [];
        foreach ($this->publicAnalysisViewChoices->forEditor($user instanceof User ? $user : null) as $view) {
            $views[$view->id] = $view;
        }

        $dataForm
            ->add('title', TextType::class, [
                'label' => 'label.statistic_title',
                'required' => true,
            ])
            ->add('text', TextareaType::class, [
                'label' => 'label.statistic_text',
                'required' => false,
                'attr' => ['rows' => 2],
            ])
            ->add('viewId', ChoiceType::class, [
                'label' => 'label.statistic_view',
                'choices' => array_keys($views),
                'choice_label' => fn (int $id): string => $this->statisticViewLabel($views[$id]),
                'group_by' => fn (int $id): string => $this->translator->trans($views[$id]->isOwn ? 'label.statistic_view_own' : 'label.statistic_view_others', [], 'content'),
                'choice_translation_domain' => false,
                'required' => true,
                'placeholder' => 'label.statistic_view_placeholder',
                'attr' => ['data-ea-widget' => 'ea-autocomplete'],
                'help' => 'help.page.statistic_view',
            ])
        ;
    }

    private function statisticViewLabel(PublicAnalysisViewChoice $view): string
    {
        return sprintf('%s (%s)', $view->title, $view->author ?? $this->translator->trans('label.statistic_view_deleted_user', [], 'content'));
    }
}
