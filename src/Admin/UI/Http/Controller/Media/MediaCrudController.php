<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\Media;

use App\Admin\UI\Form\MediaFileType;
use App\Content\Application\Media\MediaSnippetGenerator;
use App\Content\Domain\Entity\Media;
use App\Content\Domain\Enum\MediaType;
use App\Content\Infrastructure\Media\MediaUploadHandler;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @extends AbstractCrudController<Media>
 */
#[IsGranted('ROLE_ADMIN')]
final class MediaCrudController extends AbstractCrudController
{
    public function __construct(
        private readonly MediaUploadHandler $mediaUploadHandler,
        private readonly MediaSnippetGenerator $mediaSnippetGenerator,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[\Override]
    public static function getEntityFqcn(): string
    {
        return Media::class;
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular(new TranslatableMessage('label.media', domain: 'content'))
            ->setEntityLabelInPlural(new TranslatableMessage('label.media_library', domain: 'content'))
            ->setDefaultSort(['createdAt' => 'DESC', 'id' => 'DESC'])
            ->setSearchFields(['originalFilename', 'title', 'altText', 'storageKey'])
            ->overrideTemplate('crud/detail', '@Admin/media/detail.html.twig')
            ->addFormTheme('@Admin/form/media_file_theme.html.twig');
    }

    #[\Override]
    public function configureActions(Actions $actions): Actions
    {
        return $actions
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->add(Crud::PAGE_EDIT, Action::INDEX);
    }

    #[\Override]
    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(ChoiceFilter::new('type', new TranslatableMessage('label.media_type', domain: 'content'))->setTranslatableChoices([MediaType::IMAGE->value => new TranslatableMessage('label.media_type.image', domain: 'content'), MediaType::PDF->value => new TranslatableMessage('label.media_type.pdf', domain: 'content'), MediaType::DOCUMENT->value => new TranslatableMessage('label.media_type.document', domain: 'content')]))
            ->add(DateTimeFilter::new('createdAt', new TranslatableMessage('label.created', domain: 'messages')));
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.file', domain: 'admin'));
        yield TextField::new('file', new TranslatableMessage('label.media_file', domain: 'content'))
            ->setFormType(MediaFileType::class)
            ->setFormTypeOptions([
                'required' => Crud::PAGE_NEW === $pageName,
            ])
            ->onlyOnForms();
        yield TextField::new('originalFilename', 'label.original_filename')->onlyOnDetail();
        yield TextField::new('storedName', 'label.filename')->onlyOnDetail();
        yield TextField::new('mimeType', 'label.mime_type')->onlyOnDetail();
        yield IntegerField::new('size', 'label.file_size')->onlyOnDetail();
        yield IntegerField::new('width', new TranslatableMessage('admin.media.field.width', domain: 'admin'))->onlyOnDetail();
        yield IntegerField::new('height', new TranslatableMessage('admin.media.field.height', domain: 'admin'))->onlyOnDetail();
        yield ChoiceField::new('type', new TranslatableMessage('label.media_type', domain: 'content'))
            ->setChoices($this->mediaTypeChoices())
            ->renderAsBadges()
            ->hideOnForm();

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.description', domain: 'admin'));
        yield TextField::new('title', 'label.title');
        yield TextField::new('altText', new TranslatableMessage('label.image_alt', domain: 'content'))
            ->setHelp(new TranslatableMessage('help.media.alt_text', domain: 'content'))
            ->hideOnIndex();

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.metadata', domain: 'admin'));
        yield IdField::new('id')->onlyOnDetail();
        yield AssociationField::new('createdBy', 'label.uploaded_by')->hideOnForm();
        yield DateTimeField::new('createdAt', 'label.created')->onlyOnDetail();
        yield DateTimeField::new('updatedAt', 'label.updated')->onlyOnDetail();
    }

    #[\Override]
    public function configureResponseParameters(KeyValueStore $responseParameters): KeyValueStore
    {
        $responseParameters = parent::configureResponseParameters($responseParameters);

        $context = $this->getContext();
        if (!$context instanceof AdminContext) {
            return $responseParameters;
        }

        $crud = $context->getCrud();
        if (!$crud instanceof \EasyCorp\Bundle\EasyAdminBundle\Dto\CrudDto || Crud::PAGE_DETAIL !== $crud->getCurrentPage()) {
            return $responseParameters;
        }

        $entity = $context->getEntity()->getInstance();
        if ($entity instanceof Media) {
            $responseParameters->set('media_snippet', $this->mediaSnippetGenerator->generateHtml($entity));
            $responseParameters->set('media_public_url', $this->mediaSnippetGenerator->getPublicUrl($entity));
        }

        return $responseParameters;
    }

    #[\Override]
    public function persistEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        $this->mediaUploadHandler->storeAttachedFile($entityInstance);

        parent::persistEntity($entityManager, $entityInstance);
    }

    #[\Override]
    public function updateEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        $this->mediaUploadHandler->storeAttachedFile($entityInstance);

        parent::updateEntity($entityManager, $entityInstance);
    }

    /**
     * @return array<string, MediaType>
     */
    private function mediaTypeChoices(): array
    {
        return [
            $this->translator->trans('label.media_type.image', [], 'content') => MediaType::IMAGE,
            $this->translator->trans('label.media_type.pdf', [], 'content') => MediaType::PDF,
            $this->translator->trans('label.media_type.document', [], 'content') => MediaType::DOCUMENT,
        ];
    }
}
