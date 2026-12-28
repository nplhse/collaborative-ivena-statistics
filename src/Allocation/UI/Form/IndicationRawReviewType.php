<?php

declare(strict_types=1);

namespace App\Allocation\UI\Form;

use App\Allocation\Domain\Entity\IndicationRaw;
use App\Allocation\Infrastructure\Repository\IndicationNormalizedRepository;
use App\Allocation\UI\Form\Transformer\IndicationToIdTransformer;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<array<string, mixed>>
 */
final class IndicationRawReviewType extends AbstractType
{
    public function __construct(
        private readonly IndicationNormalizedRepository $indicationNormalizedRepository,
    ) {
    }

    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $raw = $options['data'] ?? null;

        $builder
            ->add('code', IntegerType::class, [
                'label' => 'label.indication.code',
                'disabled' => true,
            ])
            ->add('name', TextType::class, [
                'label' => 'label.indication.raw',
                'disabled' => true,
            ])
            ->add('target_label', TextType::class, [
                'mapped' => false,
                'required' => false,
                'label' => 'label.indication.normalized',
                'attr' => [
                    'data-controller' => 'datalist-chooser',
                ],
            ])
            // Not mapped: only "propose", "match and approve" and "correct" may set a target, the controller passes it
            // on. Mapped, every button would store a posted target and bypass the four-eyes review (#1868).
            ->add('target', HiddenType::class, [
                'mapped' => false,
                'required' => false,
                // The model transformer turns the entity into its id; without this the form would expect an object.
                'data_class' => null,
                'data' => $raw instanceof IndicationRaw ? $raw->getTarget() : null,
                'attr' => [
                    'data-datalist-chooser-id-target' => '',
                ],
            ])
            ->add('reviewComment', TextareaType::class, [
                'required' => false,
                'label' => 'label.indication.review_comment',
            ])
            ->add('propose', SubmitType::class, [
                'label' => 'btn.indication.propose_match',
                // Button keys live in the allocation domain, the field labels in messages (#2088).
                'translation_domain' => 'allocation',
            ])
            ->add('matchAndApprove', SubmitType::class, [
                'label' => 'btn.indication.match_and_approve',
                'translation_domain' => 'allocation',
            ])
            ->add('correct', SubmitType::class, [
                'label' => 'btn.indication.correct_match',
                'translation_domain' => 'allocation',
            ])
            ->add('approve', SubmitType::class, [
                'label' => 'btn.indication.approve_match',
                'translation_domain' => 'allocation',
            ])
            ->add('reject', SubmitType::class, [
                'label' => 'btn.indication.reject_match',
                'translation_domain' => 'allocation',
            ])
            ->add('notMatchable', SubmitType::class, [
                'label' => 'btn.indication.not_matchable',
                'translation_domain' => 'allocation',
            ])
            ->add('ignore', SubmitType::class, [
                'label' => 'btn.indication.ignore',
                'translation_domain' => 'allocation',
            ])
            ->add('saveComment', SubmitType::class, [
                'label' => 'btn.save.comment',
                'translation_domain' => 'allocation',
            ])
            ->add('reopen', SubmitType::class, [
                'label' => 'btn.indication.reopen',
                'translation_domain' => 'allocation',
            ])
        ;

        $builder->get('target')->addModelTransformer(
            new IndicationToIdTransformer($this->indicationNormalizedRepository)
        );
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        // The field labels are shared entity labels (label.indication.*) in messages.
        $resolver->setDefaults(['translation_domain' => 'messages']);
    }

    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'indication_raw_review';
    }
}
