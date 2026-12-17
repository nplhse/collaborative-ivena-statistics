<?php

declare(strict_types=1);

namespace App\Encounter\UI\Http\Controller\Admin;

use App\Allocation\Domain\Entity\Allocation;
use App\Encounter\Application\Contract\EncountersWithoutRecordsReaderInterface;
use App\Encounter\Application\Display\EncounterLinkRegistry;
use App\Encounter\Application\Display\EncounterRecordCountRegistry;
use App\Encounter\Domain\Entity\Encounter;
use App\Shared\UI\Filter\IdSetFilter;
use App\User\Domain\Entity\User;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Collection\EntityCollection;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\NullFilter;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Read-only list of the encounters in the back office (#2698): how each one is linked to an IVENA allocation and to
 * the records of the schemas. All hospitals, administrators only. Case key, age and sex are not shown.
 *
 * @extends AbstractCrudController<Encounter>
 *
 * @psalm-suppress UnusedClass Discovered by EasyAdmin.
 */
#[AdminRoute(path: '/encounters', name: 'encounter')]
#[IsGranted('ROLE_ADMIN')]
final class EncounterCrudController extends AbstractCrudController
{
    /** Route of the list, linked from the back office menu. */
    public const string INDEX_ROUTE = 'app_admin_dashboard_encounter_index';

    public const string DETAIL_ROUTE = 'app_admin_dashboard_encounter_detail';

    private const string RECORDS = 'records';

    private const string RECORD_PAGE = 'recordPage';

    /** @psalm-suppress PossiblyUnusedMethod Autowired. */
    public function __construct(
        private readonly EncounterRecordCountRegistry $recordCounts,
        private readonly EncounterLinkRegistry $links,
        private readonly EncountersWithoutRecordsReaderInterface $withoutRecords,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[\Override]
    public static function getEntityFqcn(): string
    {
        return Encounter::class;
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular($this->t('entity.singular'))
            ->setEntityLabelInPlural($this->t('entity.plural'))
            ->setPageTitle(Crud::PAGE_INDEX, $this->t('entity.plural'))
            ->setPageTitle(Crud::PAGE_DETAIL, fn (Encounter $encounter): TranslatableMessage => $this->t('page.detail', ['id' => (string) $encounter->getId()]))
            ->setDefaultSort(['anchorAt' => 'DESC', 'id' => 'DESC'])
            ->setPaginatorPageSize(50)
            ->setSearchFields(['id']);
    }

    #[\Override]
    public function configureActions(Actions $actions): Actions
    {
        return $actions
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->disable(Action::NEW, Action::EDIT, Action::DELETE, Action::BATCH_DELETE);
    }

    #[\Override]
    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(EntityFilter::new('hospital', $this->t('field.hospital')))
            ->add(NullFilter::new('allocation', $this->t('field.allocation'))->setChoiceLabels($this->t('filter.allocation.without'), $this->t('filter.allocation.with')))
            ->add(DateTimeFilter::new('anchorAt', $this->t('field.anchor_at')))
            ->add(IdSetFilter::new(self::RECORDS, $this->t('filter.without_records'), $this->withoutRecords->encounterIds(...)));
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield IdField::new('id', $this->t('field.id'));
        yield AssociationField::new('hospital', $this->t('field.hospital'));
        yield DateTimeField::new('anchorAt', $this->t('field.anchor_at'));
        yield AssociationField::new('allocation', $this->t('field.allocation'));
        yield TextField::new('allocationAssignedBy', $this->t('field.assignment'))
            ->setSortable(false)
            ->formatValue(fn (mixed $value, Encounter $encounter): string => $this->assignment($encounter));
        yield DateTimeField::new('allocationAssignedAt', $this->t('field.assigned_at'));
        yield Field::new(self::RECORDS, $this->t('field.records'))
            ->setVirtual(true)
            ->setSortable(false)
            ->setTemplatePath('@Encounter/admin/_record_counts.html.twig');
        if (Crud::PAGE_DETAIL === $pageName) {
            yield Field::new(self::RECORD_PAGE, $this->t('field.record_page'))
                ->setVirtual(true)
                ->setTemplatePath('@Encounter/admin/_record_page.html.twig');
        }
    }

    /**
     * The records of the shown encounters are counted once per page, after EasyAdmin has built the fields.
     */
    #[\Override]
    public function configureResponseParameters(KeyValueStore $responseParameters): KeyValueStore
    {
        $entities = $responseParameters->get('entities');
        $entity = $responseParameters->get('entity');
        $shown = $entities instanceof EntityCollection ? iterator_to_array($entities) : [];
        if ($entity instanceof EntityDto) {
            $shown[] = $entity;
        }

        /** @var array<int, EntityDto<Encounter>> $byId */
        $byId = [];
        foreach ($shown as $dto) {
            $id = $dto->getInstance() instanceof Encounter ? $dto->getInstance()->getId() : null;
            if (null !== $id) {
                $byId[$id] = $dto;
            }
        }

        $ids = array_keys($byId);
        $counts = $this->recordCounts->forEncounters($ids);
        $withoutRecords = array_flip($this->withoutRecords->encounterIds($ids));
        $pages = $entity instanceof EntityDto ? $this->links->forEncounters($ids) : [];
        foreach ($byId as $id => $dto) {
            $fields = $dto->getFields();
            $fields?->getByProperty(self::RECORDS)?->setValue(['counts' => $counts[$id] ?? [], 'empty' => isset($withoutRecords[$id])]);
            $fields?->getByProperty(self::RECORD_PAGE)?->setValue($pages[$id] ?? null);
        }

        return parent::configureResponseParameters($responseParameters);
    }

    /**
     * Automatic, or by hand with the account; EasyAdmin prints a formatted value unescaped, so the name is escaped.
     */
    private function assignment(Encounter $encounter): string
    {
        if (!$encounter->getAllocation() instanceof Allocation) {
            return '—';
        }

        $by = $encounter->getAllocationAssignedBy();
        $text = $by instanceof User
            ? $this->t('assignment.manual', ['user' => $by->getUserIdentifier()])->trans($this->translator)
            : $this->t('assignment.automatic')->trans($this->translator);

        return htmlspecialchars($text, \ENT_QUOTES);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function t(string $key, array $parameters = []): TranslatableMessage
    {
        return new TranslatableMessage('encounter.admin.list.'.$key, $parameters, 'encounter');
    }
}
