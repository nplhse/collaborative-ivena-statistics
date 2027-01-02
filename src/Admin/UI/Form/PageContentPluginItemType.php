<?php

declare(strict_types=1);

namespace App\Admin\UI\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * One plugin of the plugins block: name, short description, address of the repository, optional Composer package and icon.
 * The hidden fields hold what the editor took over from GitHub (plugin-repository controller).
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class PageContentPluginItemType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('title', TextType::class, [
                'label' => 'label.plugin_title',
            ])
            ->add('text', TextareaType::class, [
                'label' => 'label.plugin_text',
                'attr' => ['rows' => 2],
            ])
            ->add('linkUrl', TextType::class, [
                'label' => 'label.plugin_repository',
                'help' => 'help.page.plugin_repository',
                'block_prefix' => 'plugin_repository_address',
                'attr' => [
                    'data-plugin-repository-target' => 'address',
                    'data-action' => 'input->plugin-repository#clear',
                ],
            ])
            ->add('package', TextType::class, [
                'label' => 'label.plugin_package',
                'required' => false,
                'help' => 'help.page.plugin_package',
            ])
            ->add('icon', ContentIconType::class, [
                'label' => 'label.card_icon',
                'required' => false,
            ])
        ;

        foreach (['topics', 'license', 'release', 'releasedAt', 'fetchedAt'] as $field) {
            $builder->add($field, HiddenType::class, ['required' => false]);
        }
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
