<?php

declare(strict_types=1);

namespace App\User\UI\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Confirmation of the self-service account removal (#1575, ADR 052): the typed username, the current password and a
 * code of the second factor when it is switched on. The controller checks the values.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class SettingsAccountDeletionType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // The username first, as in the key change form: typing it unlocks the button.
        $builder->add('confirmUsername', TextType::class, [
            'label' => 'account_deletion.field.confirm_username',
            'label_translation_parameters' => ['username' => $options['username']],
            'constraints' => [new NotBlank()],
            'attr' => ['autocomplete' => 'off', 'spellcheck' => 'false'],
        ]);

        $builder->add('currentPassword', PasswordType::class, [
            'label' => 'label.settings.current_password',
            'constraints' => [new NotBlank()],
            'attr' => ['autocomplete' => 'current-password'],
        ]);

        if (true === $options['two_factor']) {
            $builder->add('code', TextType::class, [
                'label' => 'account_deletion.field.code',
                'help' => 'account_deletion.field.code_help',
                'constraints' => [new NotBlank()],
                'attr' => ['autocomplete' => 'one-time-code', 'inputmode' => 'numeric'],
            ]);
        }
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'user',
            'data_class' => null,
            'csrf_token_id' => 'settings_account_deletion',
            'two_factor' => false,
        ]);
        $resolver->setRequired('username');
        $resolver->setAllowedTypes('username', 'string');
        $resolver->setAllowedTypes('two_factor', 'bool');
    }
}
