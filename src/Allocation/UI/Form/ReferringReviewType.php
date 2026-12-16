<?php

declare(strict_types=1);

namespace App\Allocation\UI\Form;

use App\Allocation\Domain\Entity\Hospital;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Decision on a referring hospital term (ADR 054, section 7): a catalog hospital, a catalog place, or rejection.
 *
 * @extends AbstractType<array{hospital: Hospital|null, place: string|null}>
 */
final class ReferringReviewType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<string> $places */
        $places = $options['places'];

        $builder
            ->add('hospital', EntityType::class, [
                'class' => Hospital::class,
                'label' => 'label.referring.hospital',
                'required' => false,
                'placeholder' => 'label.referring.hospital_placeholder',
                'choice_label' => static fn (Hospital $hospital): string => '' === trim($hospital->getAddress()->getCity())
                    ? (string) $hospital->getName()
                    : \sprintf('%s (%s)', (string) $hospital->getName(), $hospital->getAddress()->getCity()),
                'choice_translation_domain' => false,
                'query_builder' => static fn (EntityRepository $repository): QueryBuilder => $repository->createQueryBuilder('h')
                    ->orderBy('h.name', \SortDirection::Ascending),
            ])
            ->add('place', ChoiceType::class, [
                'label' => 'label.referring.place',
                'required' => false,
                'placeholder' => 'label.referring.place_placeholder',
                'choices' => array_combine($places, $places),
                'choice_translation_domain' => false,
            ])
            ->add('reopen', SubmitType::class, ['label' => 'btn.referring.reopen'])
            ->add('reject', SubmitType::class, ['label' => 'btn.referring.reject'])
            ->add('markPlace', SubmitType::class, ['label' => 'btn.referring.mark_place'])
            ->add('assignHospital', SubmitType::class, ['label' => 'btn.referring.assign_hospital']);
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'allocation',
            'places' => [],
        ]);
        $resolver->setAllowedTypes('places', 'string[]');
    }

    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'referring_review';
    }
}
