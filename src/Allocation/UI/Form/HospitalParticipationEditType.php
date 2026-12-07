<?php

declare(strict_types=1);

namespace App\Allocation\UI\Form;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\SubmissionRhythm;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Participation in the project and the submission rhythm the hospital agreed to (#2101, ADR 051).
 *
 * @extends AbstractType<Hospital>
 */
final class HospitalParticipationEditType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('isParticipating', CheckboxType::class, [
                'label' => 'label.is_participating',
                'required' => false,
            ])
            // Optional: without a rhythm the reminder stays monthly and the upload cycle is derived (ADR 051).
            ->add('submissionRhythm', ChoiceType::class, [
                'label' => new TranslatableMessage('hospital.submission_rhythm.label', domain: 'allocation'),
                'help' => new TranslatableMessage('hospital.submission_rhythm.help', domain: 'allocation'),
                'required' => false,
                'placeholder' => new TranslatableMessage('hospital.submission_rhythm.not_chosen', domain: 'allocation'),
                'choices' => SubmissionRhythm::cases(),
                'choice_label' => static fn (SubmissionRhythm $rhythm): TranslatableMessage => new TranslatableMessage('hospital.submission_rhythm.choice.'.$rhythm->value, domain: 'allocation'),
                'choice_value' => static fn (?SubmissionRhythm $rhythm): ?string => $rhythm?->value,
            ]);
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Hospital::class,
            'translation_domain' => 'messages',
        ]);
    }
}
