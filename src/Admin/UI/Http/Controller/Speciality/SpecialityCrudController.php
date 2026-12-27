<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\Speciality;

use App\Admin\UI\Http\Controller\CatalogNamePrefill;
use App\Allocation\Application\ReferenceCatalog\Validation\ReferenceNameAvailable;
use App\Allocation\Domain\Entity\Speciality;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * @extends AbstractCrudController<Speciality>
 */
#[IsGranted('ROLE_ADMIN')]
final class SpecialityCrudController extends AbstractCrudController
{
    #[\Override]
    public static function getEntityFqcn(): string
    {
        return Speciality::class;
    }

    #[\Override]
    public function createEntity(string $entityFqcn): Speciality
    {
        $speciality = new Speciality();
        $name = CatalogNamePrefill::fromRequest($this->getContext()?->getRequest());
        if (null !== $name) {
            $speciality->setName($name);
        }

        return $speciality;
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        $formOptions = ['constraints' => [new ReferenceNameAvailable()]];

        return $crud
            ->setEntityLabelInSingular(new TranslatableMessage('admin.speciality.entity.singular', domain: 'admin'))
            ->setEntityLabelInPlural(new TranslatableMessage('admin.speciality.entity.plural', domain: 'admin'))
            ->setSearchFields(['id', 'name'])
            ->setDefaultSort(['name' => 'ASC'])
            ->setFormOptions($formOptions, $formOptions);
    }

    #[\Override]
    public function configureActions(Actions $actions): Actions
    {
        return $actions
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->add(Crud::PAGE_INDEX, Action::new('aliases', new TranslatableMessage('admin.reference_name_alias.action.manage', domain: 'admin'), 'fas fa-tags')
                ->linkToUrl(fn (): string => $this->container->get(AdminUrlGenerator::class)->unsetAll()->setController(SpecialityAliasCrudController::class)->setAction(Action::INDEX)->generateUrl())
                ->createAsGlobalAction())
            ->add(Crud::PAGE_EDIT, Action::INDEX);
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield IdField::new('id')
            ->onlyOnDetail();
        yield TextField::new('name', new TranslatableMessage('label.name', domain: 'messages'));
        yield TextareaField::new('aliasDetail', new TranslatableMessage('admin.department.field.aliases', domain: 'admin'))
            ->onlyOnDetail();
        yield DateTimeField::new('createdAt', new TranslatableMessage('label.created', domain: 'messages'))
            ->setFormat('dd.MM.yyyy HH:mm')
            ->hideOnForm();
        yield DateTimeField::new('updatedAt', new TranslatableMessage('label.updated', domain: 'messages'))
            ->setFormat('dd.MM.yyyy HH:mm')
            ->hideOnForm();
        yield AssociationField::new('createdBy', new TranslatableMessage('label.created_by', domain: 'messages'))
            ->onlyOnDetail();
        yield AssociationField::new('updatedBy', new TranslatableMessage('label.updated_by', domain: 'messages'))
            ->onlyOnDetail();
    }
}
