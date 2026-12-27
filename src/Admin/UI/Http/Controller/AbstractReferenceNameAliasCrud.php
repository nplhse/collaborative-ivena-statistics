<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller;

use App\Allocation\Application\ReferenceCatalog\ReferenceNameAliasClassification;
use App\Allocation\Application\ReferenceCatalog\Validation\ReferenceNameAvailable;
use App\Allocation\Domain\Entity\ReferenceNameAlias;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Aliases of one catalog type: other spellings the import resolves to an entry of the catalog.
 *
 * @template T of ReferenceNameAlias
 *
 * @extends AbstractCrudController<T>
 */
abstract class AbstractReferenceNameAliasCrud extends AbstractCrudController
{
    /** Where the alias came from; aliases of a catalog package keep the source of the package. */
    protected const string SOURCE = 'admin';

    /** Property of the alias that holds the catalog entry; also the key of its labels. */
    abstract protected function ownerProperty(): string;

    /**
     * @return T
     */
    abstract protected function createAlias(string $name, string $classification): ReferenceNameAlias;

    /**
     * @return T
     */
    #[\Override]
    public function createEntity(string $entityFqcn): ReferenceNameAlias
    {
        return $this->createAlias(
            CatalogNamePrefill::fromRequest($this->getContext()?->getRequest()) ?? '',
            ReferenceNameAliasClassification::UnambiguousAlias->value,
        );
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        $formOptions = ['constraints' => [new ReferenceNameAvailable()]];

        return $crud
            ->setEntityLabelInSingular(new TranslatableMessage(\sprintf('admin.%s_alias.entity.singular', $this->ownerProperty()), domain: 'admin'))
            ->setEntityLabelInPlural(new TranslatableMessage(\sprintf('admin.%s_alias.entity.plural', $this->ownerProperty()), domain: 'admin'))
            ->setSearchFields(['name', $this->ownerProperty().'.name'])
            ->setDefaultSort(['name' => 'ASC'])
            ->setFormOptions($formOptions, $formOptions);
    }

    #[\Override]
    public function configureActions(Actions $actions): Actions
    {
        return $actions
            ->add(Crud::PAGE_EDIT, Action::INDEX);
    }

    #[\Override]
    public function configureFilters(Filters $filters): Filters
    {
        return $filters->add($this->ownerProperty());
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('name', new TranslatableMessage('admin.reference_name_alias.field.name', domain: 'admin'))
            ->setFormTypeOption('empty_data', '');
        yield AssociationField::new($this->ownerProperty(), new TranslatableMessage(\sprintf('admin.%s.entity.singular', $this->ownerProperty()), domain: 'admin'))
            // Without the empty option the form would preselect the first entry.
            ->setFormTypeOption('placeholder', '');
        yield TextareaField::new('note', new TranslatableMessage('admin.field.note', domain: 'admin'))
            ->setRequired(false);
    }
}
