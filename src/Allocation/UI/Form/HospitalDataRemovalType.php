<?php

declare(strict_types=1);

namespace App\Allocation\UI\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Confirmation of the removal of a hospital's data (#1539): the hospital name typed by hand, as for the key change.
 * The controller compares the name.
 *
 * @extends AbstractType<array{confirmName: string|null}>
 */
final class HospitalDataRemovalType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('confirmName', TextType::class, [
            'label' => 'hospital_data_removal.field.confirm_name',
            'help' => 'hospital_data_removal.field.confirm_name_help',
            // The name is escaped here because the help is rendered as HTML to emphasise it.
            'help_translation_parameters' => ['name' => '<strong><em>'.htmlspecialchars($options['hospital_name'], \ENT_QUOTES).'</em></strong>'],
            'help_html' => true,
            'help_attr' => ['class' => 'text-danger'],
            'attr' => ['autocomplete' => 'off', 'spellcheck' => 'false'],
            'constraints' => [new NotBlank()],
        ]);
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'allocation',
            'hospital_name' => '',
        ]);
        $resolver->setAllowedTypes('hospital_name', 'string');
    }
}
