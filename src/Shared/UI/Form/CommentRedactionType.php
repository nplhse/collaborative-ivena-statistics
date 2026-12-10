<?php

declare(strict_types=1);

namespace App\Shared\UI\Form;

use App\Shared\Application\Redaction\RedactionReason;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * Redaction of a comment by an administrator (ADR 052, section 6): the text without the personal details and a reason
 * category. There is no free-text reason, so the reason cannot hold personal details again.
 *
 * @extends AbstractType<array{text: string, reason: RedactionReason|null}>
 */
final class CommentRedactionType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('text', TextareaType::class, [
                'label' => 'redaction.field.text',
                'help' => 'redaction.field.text_help',
                'constraints' => [new NotBlank(), new Length(max: $options['max_length'])],
                'attr' => ['rows' => 8],
            ])
            ->add('reason', EnumType::class, [
                'class' => RedactionReason::class,
                'label' => 'redaction.field.reason',
                'choice_label' => static fn (RedactionReason $reason): string => $reason->labelKey(),
                'placeholder' => 'redaction.field.reason_placeholder',
                'constraints' => [new NotNull()],
            ]);
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'shared',
            'csrf_token_id' => 'comment_redaction',
            'max_length' => 5000,
        ]);
        $resolver->setAllowedTypes('max_length', 'int');
    }
}
