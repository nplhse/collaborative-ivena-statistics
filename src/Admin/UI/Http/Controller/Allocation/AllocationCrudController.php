<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\Allocation;

use App\Admin\UI\Http\Controller\TranslatedEnumChoices;
use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationTransportType;
use App\Allocation\Domain\Enum\AllocationUrgency;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * @extends AbstractCrudController<Allocation>
 */
#[IsGranted('ROLE_ADMIN')]
final class AllocationCrudController extends AbstractCrudController
{
    #[\Override]
    public static function getEntityFqcn(): string
    {
        return Allocation::class;
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular(new TranslatableMessage('admin.allocation.entity.singular', domain: 'admin'))
            ->setEntityLabelInPlural(new TranslatableMessage('admin.allocation.entity.plural', domain: 'admin'))
            ->setSearchFields(['id', 'import.name', 'hospital.name', 'indicationRaw.name'])
            // Imported allocations often share created_at; id makes the order unique, so paging neither repeats nor
            // skips a row (#2312).
            ->setDefaultSort(['createdAt' => 'DESC', 'id' => 'DESC'])
            // The list joins no collection (only to-one associations for search and sort), so the paginator can read
            // one page directly instead of first collecting distinct ids over the whole table (#1197).
            ->setPaginatorFetchJoinCollection(false);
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
            ->add(EntityFilter::new('hospital', new TranslatableMessage('admin.hospital.entity.singular', domain: 'admin')))
            ->add(EntityFilter::new('import', new TranslatableMessage('label.import', domain: 'admin'))->autocomplete())
            ->add(EntityFilter::new('dispatchArea', new TranslatableMessage('admin.dispatch_area.entity.singular', domain: 'admin')))
            ->add(DateTimeFilter::new('arrivalAt', new TranslatableMessage('label.arrival_at', domain: 'messages')))
            ->add(EntityFilter::new('speciality', new TranslatableMessage('label.speciality', domain: 'messages')))
            ->add(EntityFilter::new('department', new TranslatableMessage('label.department', domain: 'messages')));
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.overview', domain: 'admin'));
        yield AssociationField::new('import', new TranslatableMessage('label.import', domain: 'admin'));
        yield AssociationField::new('indicationRaw', new TranslatableMessage('admin.indication_raw.entity.singular', domain: 'admin'));
        yield AssociationField::new('hospital', new TranslatableMessage('admin.hospital.entity.singular', domain: 'admin'));
        yield DateTimeField::new('createdAt', new TranslatableMessage('label.created', domain: 'messages'))
            ->setFormat('dd.MM.yyyy HH:mm')
            ->hideOnForm();
        yield AssociationField::new('dispatchArea', new TranslatableMessage('admin.dispatch_area.entity.singular', domain: 'admin'))
            ->hideOnIndex();
        yield AssociationField::new('state', new TranslatableMessage('label.state', domain: 'messages'))
            ->hideOnIndex();
        yield DateTimeField::new('arrivalAt', new TranslatableMessage('label.arrival_at', domain: 'messages'))
            ->setFormat('dd.MM.yyyy HH:mm')
            ->hideOnIndex();

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.patient', domain: 'admin'));
        yield TranslatedEnumChoices::field('gender', new TranslatableMessage('label.gender', domain: 'messages'), AllocationGender::class, static fn (AllocationGender $gender): string => 'label.gender.'.strtolower($gender->name), 'messages')
            ->hideOnIndex();
        yield IntegerField::new('age', new TranslatableMessage('label.age', domain: 'messages'))
            ->hideOnIndex();

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.clinical', domain: 'admin'));
        yield BooleanField::new('requiresResus', new TranslatableMessage('label.requires_resus', domain: 'messages'))
            ->hideOnIndex();
        yield BooleanField::new('requiresCathlab', new TranslatableMessage('label.requires_cathlab', domain: 'messages'))
            ->hideOnIndex();
        yield BooleanField::new('isCPR', new TranslatableMessage('label.is_cpr', domain: 'messages'))
            ->hideOnIndex();
        yield BooleanField::new('isVentilated', new TranslatableMessage('label.is_ventilated', domain: 'messages'))
            ->hideOnIndex();
        yield BooleanField::new('isShock', new TranslatableMessage('label.is_shock', domain: 'messages'))
            ->hideOnIndex();
        yield BooleanField::new('isPregnant', new TranslatableMessage('label.pregnant', domain: 'messages'))
            ->hideOnIndex();
        yield BooleanField::new('isWorkAccident', new TranslatableMessage('label.is_work_accident', domain: 'messages'))
            ->hideOnIndex();
        yield BooleanField::new('isWithPhysician', new TranslatableMessage('admin.allocation.field.with_physician', domain: 'admin'))
            ->hideOnIndex();

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.transport', domain: 'admin'));
        yield TranslatedEnumChoices::field('transportType', new TranslatableMessage('label.transport_type', domain: 'messages'), AllocationTransportType::class, static fn (AllocationTransportType $type): string => 'label.transportType.'.strtolower($type->name), 'messages')
            ->hideOnIndex();
        yield TranslatedEnumChoices::field('urgency', new TranslatableMessage('label.urgency', domain: 'messages'), AllocationUrgency::class, static fn (AllocationUrgency $urgency): string => 'allocation.urgency.'.$urgency->value, 'allocation')
            ->hideOnIndex();
        yield AssociationField::new('speciality', new TranslatableMessage('label.speciality', domain: 'messages'))
            ->hideOnIndex();
        yield AssociationField::new('department', new TranslatableMessage('label.department', domain: 'messages'))
            ->hideOnIndex();
        yield BooleanField::new('departmentWasClosed', new TranslatableMessage('field.departmentWasClosed', domain: 'messages'))
            ->hideOnIndex();

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.indications', domain: 'admin'));
        yield AssociationField::new('occasion', new TranslatableMessage('label.occasion', domain: 'messages'))
            ->hideOnIndex();
        yield AssociationField::new('assignment', new TranslatableMessage('label.assignment', domain: 'messages'))
            ->hideOnIndex();
        yield AssociationField::new('infection', new TranslatableMessage('label.infection', domain: 'messages'))
            ->hideOnIndex();
        yield AssociationField::new('indicationNormalized', new TranslatableMessage('admin.indication_normalized.entity.singular', domain: 'admin'))
            ->hideOnIndex();
        yield AssociationField::new('assessment', new TranslatableMessage('label.assessment', domain: 'messages'))
            ->hideOnIndex();

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.secondary', domain: 'admin'));
        yield AssociationField::new('secondaryTransport', new TranslatableMessage('label.secondary_transport', domain: 'messages'))
            ->hideOnIndex();
        yield AssociationField::new('secondaryIndicationRaw', new TranslatableMessage('admin.allocation.field.secondary_indication_raw', domain: 'admin'))
            ->hideOnIndex();
        yield AssociationField::new('secondaryIndicationNormalized', new TranslatableMessage('admin.allocation.field.secondary_indication_normalized', domain: 'admin'))
            ->hideOnIndex();

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.metadata', domain: 'admin'));
        yield IdField::new('id')
            ->onlyOnDetail();
        yield TextField::new('caseIdHash', new TranslatableMessage('admin.allocation.field.case_id_hash', domain: 'admin'))
            ->hideOnIndex();
        // The IVENA free text (`notes`) is never shown: it can contain personal data and is not analysed (#1549).
    }
}
