<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\Hospital;

use App\Allocation\Domain\Entity\HospitalShortName;
use App\Allocation\Infrastructure\Repository\HospitalShortNameSightingRepository;
use App\Shared\Infrastructure\Audit\AuditContext;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\NullFilter;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * IVENA hospital short names (#2646, ADR 055): admins add names, assign them to a hospital, release and delete them.
 * The filter "unassigned" lists the names found in stored files that nobody assigned yet; the search finds the names of a
 * hospital.
 *
 * @extends AbstractCrudController<HospitalShortName>
 */
#[IsGranted('ROLE_ADMIN')]
final class HospitalShortNameCrudController extends AbstractCrudController
{
    public function __construct(
        private readonly AuditContext $auditContext,
        private readonly HospitalShortNameSightingRepository $sightingRepository,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[\Override]
    public static function getEntityFqcn(): string
    {
        return HospitalShortName::class;
    }

    #[\Override]
    public function createEntity(string $entityFqcn): HospitalShortName
    {
        // The form sets the name; the validation refuses an empty one.
        return new HospitalShortName('');
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular(new TranslatableMessage('admin.hospital_short_name.entity.singular', domain: 'admin'))
            ->setEntityLabelInPlural(new TranslatableMessage('admin.hospital_short_name.entity.plural', domain: 'admin'))
            ->setSearchFields(['name', 'hospital.name'])
            ->setDefaultSort(['name' => 'ASC']);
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
            ->add(NullFilter::new('hospital', new TranslatableMessage('admin.hospital_short_name.filter.assignment', domain: 'admin'))->setChoiceLabels(
                new TranslatableMessage('admin.hospital_short_name.filter.unassigned', domain: 'admin'),
                new TranslatableMessage('admin.hospital_short_name.filter.assigned', domain: 'admin'),
            ));
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield IdField::new('id')
            ->onlyOnDetail();
        yield TextField::new('name', new TranslatableMessage('admin.hospital_short_name.field.name', domain: 'admin'))
            ->setFormTypeOption('empty_data', '');
        yield AssociationField::new('hospital', new TranslatableMessage('admin.hospital.entity.singular', domain: 'admin'))
            ->setRequired(false)
            ->formatValue(fn (mixed $value): string => null === $value
                ? htmlspecialchars($this->translator->trans('admin.hospital_short_name.unassigned', [], 'admin'))
                : htmlspecialchars((string) $value));
        yield TextField::new('foundIn', new TranslatableMessage('admin.hospital_short_name.field.found_in', domain: 'admin'))
            ->onlyOnDetail()
            ->setValue('')
            ->formatValue(fn (mixed $_, HospitalShortName $shortName): string => $this->foundIn($shortName));
        yield DateTimeField::new('createdAt', new TranslatableMessage('label.created', domain: 'messages'))
            ->hideOnForm();
        yield DateTimeField::new('updatedAt', new TranslatableMessage('label.updated', domain: 'messages'))
            ->hideOnForm();
    }

    #[\Override]
    public function persistEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        $this->auditContext->beginIntent('hospital_short_name.admin.created', ['source' => 'easyadmin']);
        try {
            parent::persistEntity($entityManager, $entityInstance);
        } finally {
            $this->auditContext->endIntent();
        }
    }

    #[\Override]
    public function updateEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        $this->auditContext->beginIntent('hospital_short_name.admin.updated', ['source' => 'easyadmin']);
        try {
            parent::updateEntity($entityManager, $entityInstance);
        } finally {
            $this->auditContext->endIntent();
        }
    }

    #[\Override]
    public function deleteEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        $this->auditContext->beginIntent('hospital_short_name.admin.deleted', ['source' => 'easyadmin']);
        try {
            parent::deleteEntity($entityManager, $entityInstance);
        } finally {
            $this->auditContext->endIntent();
        }
    }

    /** Escaped: EasyAdmin renders the formatted value as markup. */
    private function foundIn(HospitalShortName $shortName): string
    {
        $lines = [];
        foreach ($this->sightingRepository->findForShortNames([$shortName])[(int) $shortName->getId()] ?? [] as $sighting) {
            $lines[] = htmlspecialchars($this->translator->trans('hospital_short_names.found_in.rows', [
                'hospital' => (string) $sighting->getHospital()->getName(),
                'rows' => $sighting->getRowCount(),
            ], 'allocation'));
        }

        return [] === $lines ? '–' : implode('<br>', $lines);
    }
}
