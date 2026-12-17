<?php

declare(strict_types=1);

namespace App\Allocation\UI\Form;

use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Enum\VehicleType;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Decision on one vehicle spelling (ADR 054). The dispatch area is a choice only for a spelling with a regional code;
 * the controller checks that confirming has one.
 *
 * @extends AbstractType<array{type: VehicleType, dispatchArea: DispatchArea|null, applyToCode: bool}>
 */
final class VehicleReviewType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('type', EnumType::class, [
                'class' => VehicleType::class,
                'label' => 'label.vehicle.type',
                'choice_label' => static fn (VehicleType $type): string => 'vehicle.type.'.$type->value,
            ])
            ->add('dispatchArea', EntityType::class, [
                'class' => DispatchArea::class,
                'label' => 'label.vehicle.dispatch_area',
                'required' => false,
                'disabled' => !$options['has_region_code'],
                'placeholder' => 'label.vehicle.dispatch_area_placeholder',
                'choice_label' => 'name',
                'choice_translation_domain' => false,
                'group_by' => static fn (DispatchArea $area): string => (string) $area->getState()?->getName(),
                'query_builder' => static fn (EntityRepository $repository): QueryBuilder => $repository->createQueryBuilder('d')
                    ->leftJoin('d.state', 's')
                    ->addSelect('s')
                    ->orderBy('s.name', \SortDirection::Ascending)
                    ->addOrderBy('d.name', \SortDirection::Ascending),
            ])
            ->add('applyToCode', CheckboxType::class, [
                'label' => false,
                'required' => false,
            ])
            ->add('reopen', SubmitType::class, ['label' => 'btn.vehicle.reopen'])
            ->add('reject', SubmitType::class, ['label' => 'btn.vehicle.reject'])
            ->add('confirm', SubmitType::class, ['label' => 'btn.vehicle.confirm']);
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'allocation',
            'has_region_code' => false,
        ]);
        $resolver->setAllowedTypes('has_region_code', 'bool');
    }

    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'vehicle_review';
    }
}
