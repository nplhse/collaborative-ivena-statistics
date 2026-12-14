<?php

declare(strict_types=1);

namespace App\Allocation\UI\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Confirmation of the removal of a hospital's data (#1539): the hospital name typed by hand, as for the key change,
 * the current password and a code of the second factor when it is switched on (#2515), as for the account removal.
 * The controller checks the values.
 *
 * @extends AbstractType<array{confirmName: string|null, currentPassword: string|null, code?: string|null}>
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

        $builder->add('currentPassword', PasswordType::class, [
            'label' => 'hospital_data_removal.field.current_password',
            'constraints' => [new NotBlank()],
            'attr' => ['autocomplete' => 'current-password'],
        ]);

        if (true === $options['two_factor']) {
            $builder->add('code', TextType::class, [
                'label' => 'hospital_data_removal.field.code',
                'help' => 'hospital_data_removal.field.code_help',
                'constraints' => [new NotBlank()],
                'attr' => ['autocomplete' => 'one-time-code', 'inputmode' => 'numeric'],
            ]);
        }
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'allocation',
            'hospital_name' => '',
            'two_factor' => false,
        ]);
        $resolver->setAllowedTypes('hospital_name', 'string');
        $resolver->setAllowedTypes('two_factor', 'bool');
    }
}
