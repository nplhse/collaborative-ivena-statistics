<?php

declare(strict_types=1);

namespace App\Admin\UI\Form;

use App\Content\Domain\Entity\Media;
use App\Content\Domain\Enum\MediaType;
use App\Content\Infrastructure\Repository\MediaRepository;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * One image of the features block (#433), chosen from the media library.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class PageContentFeatureMediaType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('mediaId', EntityType::class, [
                'class' => Media::class,
                'label' => 'label.media_image',
                'required' => true,
                'placeholder' => '',
                'choice_label' => static fn (Media $media): string => (string) $media,
                'query_builder' => static fn (MediaRepository $repository): QueryBuilder => $repository->createQueryBuilder('m')
                    ->andWhere('m.type = :type')
                    ->setParameter('type', MediaType::IMAGE)
                    ->orderBy('m.createdAt', \SortDirection::Descending),
            ])
            ->add('alt', TextType::class, [
                'label' => 'label.image_alt',
                'required' => false,
                'help' => 'help.page.feature_image_alt',
            ])
            ->add('caption', TextType::class, [
                'label' => 'label.image_caption',
                'required' => false,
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
