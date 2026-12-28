<?php

declare(strict_types=1);

namespace App\Admin\UI\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * One entry of the features block (#433): optional icon, title, plain text and optional link.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class PageContentFeatureItemType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('icon', ContentIconType::class, [
                'label' => 'label.card_icon',
                'required' => false,
                'help' => 'help.page.highlight_icon',
            ])
            ->add('title', TextType::class, [
                'label' => 'label.card_title',
                'required' => true,
            ])
            ->add('text', TextareaType::class, [
                'label' => 'label.feature_text',
                'required' => false,
                'attr' => ['rows' => 3],
            ])
            ->add('linkUrl', TextType::class, [
                'label' => 'label.card_link_url',
                'required' => false,
                'help' => 'help.page.card_link_url',
            ])
            ->add('linkLabel', TextType::class, [
                'label' => 'label.card_link_label',
                'required' => false,
                'help' => 'help.page.card_link_label',
            ])
        ;
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => null,
            'translation_domain' => 'content',
        ]);
    }
}
