<?php

declare(strict_types=1);

namespace App\Import\UI\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Imports the stored file of an allocation import for another hospital (#2647): type, hospital and file are fixed,
 * only the name can be changed. The upload authority is asked as in the upload form (#1565).
 *
 * @extends AbstractType<array{name: string, uploadAuthority?: bool}>
 */
final class ImportForOtherHospitalType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('name', TextType::class, [
            'label' => 'label.import.name',
            'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 255)],
        ]);

        if (true === $options['confirms_authority']) {
            $builder->add(ImportCreateType::FIELD_UPLOAD_AUTHORITY, CheckboxType::class, [
                'label' => 'label.import.upload_authority',
                'constraints' => [new Assert\IsTrue(message: 'validation.import.upload_authority_required')],
            ]);
        }
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'confirms_authority' => false,
            'translation_domain' => 'import',
        ]);
        $resolver->setAllowedTypes('confirms_authority', 'bool');
    }
}
