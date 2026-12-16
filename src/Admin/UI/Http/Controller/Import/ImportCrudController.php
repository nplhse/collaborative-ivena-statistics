<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\Import;

use App\Admin\Application\Service\ImportRejectionRate;
use App\Admin\UI\Http\Controller\ImportReject\ImportRejectCrudController;
use App\Admin\UI\Http\Controller\JobRun\JobRunCrudController;
use App\Admin\UI\Http\Controller\TranslatedEnumChoices;
use App\Import\Application\Contracts\ImportDeletionRefusedException;
use App\Import\Application\Service\ImportDeletionService;
use App\Import\Application\Service\ImportExportPeriodDeriver;
use App\Import\Application\Service\ImportTypeExtensionRegistry;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportExportPeriodSource;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Domain\ValueObject\ImportFileFormatProfile;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\Option\EA;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\NumericFilter;
use EasyCorp\Bundle\EasyAdminBundle\Form\Type\ComparisonType;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGeneratorInterface;
use EasyCorp\Bundle\EasyAdminBundle\Twig\Component\Option\BadgeVariant;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @extends AbstractCrudController<Import>
 */
#[IsGranted('ROLE_ADMIN')]
final class ImportCrudController extends AbstractCrudController
{
    public function __construct(
        private readonly ImportDeletionService $importDeletionService,
        private readonly AdminUrlGeneratorInterface $adminUrlGenerator,
        private readonly ImportExportPeriodDeriver $exportPeriodDeriver,
        private readonly ManagerRegistry $managerRegistry,
        private readonly ImportTypeExtensionRegistry $typeExtensions,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[\Override]
    public static function getEntityFqcn(): string
    {
        return Import::class;
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular(new TranslatableMessage('admin.import.entity.singular', domain: 'admin'))
            ->setEntityLabelInPlural(new TranslatableMessage('admin.import.entity.plural', domain: 'admin'))
            ->setSearchFields(['id', 'name', 'hospital.name'])
            ->setDefaultSort(['createdAt' => 'DESC', 'id' => 'DESC']);
    }

    #[\Override]
    public function configureActions(Actions $actions): Actions
    {
        $rejects = Action::new(
            'importRejects',
            new TranslatableMessage('admin.import.action.rejects', domain: 'admin'),
            'fas fa-ban',
        )
            ->linkToUrl(fn (Import $import): string => $this->adminUrlGenerator
                ->unsetAll()
                ->setController(ImportRejectCrudController::class)
                ->setAction(Action::INDEX)
                ->set(EA::FILTERS, [
                    'import' => [
                        'comparison' => ComparisonType::EQ,
                        'value' => $import->getId(),
                    ],
                ])
                ->generateUrl());

        $batchItems = Action::new(
            'importBatchItems',
            new TranslatableMessage('admin.import.action.batch_items', domain: 'admin'),
            'fas fa-list-check',
        )
            ->linkToUrl(fn (Import $import): string => $this->adminUrlGenerator
                ->unsetAll()
                ->setController(ImportBatchRunItemCrudController::class)
                ->setAction(Action::INDEX)
                ->set(EA::FILTERS, [
                    'importId' => [
                        'comparison' => ComparisonType::EQ,
                        'value' => $import->getId(),
                    ],
                ])
                ->generateUrl());

        $jobRuns = Action::new(
            'importJobRuns',
            new TranslatableMessage('admin.import.action.job_runs', domain: 'admin'),
            'fas fa-stopwatch',
        )
            ->linkToUrl(fn (Import $import): string => $this->adminUrlGenerator
                ->unsetAll()
                ->setController(JobRunCrudController::class)
                ->setAction(Action::INDEX)
                ->set(EA::FILTERS, [
                    'importId' => [
                        'comparison' => ComparisonType::EQ,
                        'value' => $import->getId(),
                    ],
                ])
                ->generateUrl());

        return $actions
            ->disable(Action::NEW)
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->add(Crud::PAGE_EDIT, Action::INDEX)
            ->add(Crud::PAGE_DETAIL, $rejects)
            ->add(Crud::PAGE_DETAIL, $batchItems)
            ->add(Crud::PAGE_DETAIL, $jobRuns);
    }

    #[\Override]
    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(EntityFilter::new('hospital', new TranslatableMessage('admin.hospital.entity.singular', domain: 'admin')))
            ->add(ChoiceFilter::new('status', new TranslatableMessage('label.status', domain: 'messages'))->setTranslatableChoices(TranslatedEnumChoices::choices(ImportStatus::cases(), static fn (ImportStatus $status): string => 'import.status.label.'.strtolower($status->value), 'import')))
            ->add(ChoiceFilter::new('type', new TranslatableMessage('import.field.type', domain: 'import'))->setTranslatableChoices(TranslatedEnumChoices::choices(ImportType::cases(), static fn (ImportType $type): string => 'import.type.label.'.strtolower($type->value), 'import')))
            ->add(DateTimeFilter::new('createdAt', new TranslatableMessage('label.created', domain: 'messages')))
            ->add(NumericFilter::new('rowCount', new TranslatableMessage('import.field.rowCount', domain: 'import')))
            ->add(NumericFilter::new('rowsPassed', new TranslatableMessage('import.field.rowsPassed', domain: 'import')))
            ->add(NumericFilter::new('rowsRejected', new TranslatableMessage('import.field.rowsRejected', domain: 'import')));
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.overview', domain: 'admin'));
        yield TextField::new('name', new TranslatableMessage('label.name', domain: 'messages'))
            ->setSortable(true);

        yield AssociationField::new('hospital', new TranslatableMessage('admin.hospital.entity.singular', domain: 'admin'));

        yield TranslatedEnumChoices::field('status', new TranslatableMessage('label.status', domain: 'messages'), ImportStatus::class, static fn (ImportStatus $status): string => 'import.status.label.'.strtolower($status->value), 'import')
            ->setDisabled()
            ->renderAsBadges([
                ImportStatus::PENDING->value => 'secondary',
                ImportStatus::RUNNING->value => 'info',
                ImportStatus::COMPLETED->value => 'success',
                ImportStatus::PARTIAL->value => 'warning',
                ImportStatus::FAILED->value => 'danger',
                ImportStatus::CANCELLED->value => 'secondary',
            ])
            ->setBadgeVariant(BadgeVariant::Dot);
        yield TranslatedEnumChoices::field('type', new TranslatableMessage('import.field.type', domain: 'import'), ImportType::class, static fn (ImportType $type): string => 'import.type.label.'.strtolower($type->value), 'import')
            ->setDisabled()
            ->renderAsBadges();
        yield DateTimeField::new('createdAt', new TranslatableMessage('label.created', domain: 'messages'))
            ->setFormat('dd.MM.yy HH:mm')
            ->hideOnForm();

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.row_stats', domain: 'admin'));
        yield IntegerField::new('rowCount', new TranslatableMessage('import.field.rowCount', domain: 'import'))
            ->onlyOnDetail();
        yield IntegerField::new('rowsPassed', new TranslatableMessage('import.field.rowsPassed', domain: 'import'))
            ->onlyOnDetail();
        yield IntegerField::new('rowsRejected', new TranslatableMessage('import.field.rowsRejected', domain: 'import'))
            ->hideOnForm()
            ->setSortable(true);
        // Rejected per row read, coloured (#2661); computed, so it cannot be sorted.
        yield Field::new('rejectionRate', new TranslatableMessage('import.field.rejectionRateShort', domain: 'import'))
            ->onlyOnIndex()
            ->setVirtual(true)
            ->setSortable(false)
            ->formatValue(static fn (mixed $value, Import $import): ?ImportRejectionRate => ImportRejectionRate::of($import->getRowCount(), $import->getRowsRejected()))
            ->setTemplatePath('@Admin/crud/field/import_rejection_rate.html.twig')
            ->setTextAlign('right');
        yield IntegerField::new('rowsDeduplicated', new TranslatableMessage('import.field.rowsDeduplicated', domain: 'import'))
            ->onlyOnDetail();
        yield IntegerField::new('rowsDeduplicatedDiscarded', new TranslatableMessage('import.field.rowsDeduplicatedDiscarded', domain: 'import'))
            ->onlyOnDetail();
        yield IntegerField::new('rowsDeduplicatedReplaced', new TranslatableMessage('import.field.rowsDeduplicatedReplaced', domain: 'import'))
            ->onlyOnDetail();
        yield IntegerField::new('runCount', new TranslatableMessage('import.field.runCount', domain: 'import'))
            ->onlyOnDetail();
        yield IntegerField::new('runTime', new TranslatableMessage('admin.import.field.runtime_ms', domain: 'admin'))
            ->onlyOnDetail();

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.export_period', domain: 'admin'))
            ->setHelp(new TranslatableMessage('admin.import.export_period.help', domain: 'admin'));
        yield DateTimeField::new('exportStartsAt', new TranslatableMessage('admin.import.field.export_starts_at', domain: 'admin'))
            ->setFormat('dd.MM.yy HH:mm')
            ->hideOnIndex();
        yield DateTimeField::new('exportEndsAt', new TranslatableMessage('admin.import.field.export_ends_at', domain: 'admin'))
            ->setFormat('dd.MM.yy HH:mm')
            ->hideOnIndex();
        $periodSourceLabel = static fn (ImportExportPeriodSource $source): TranslatableMessage => new TranslatableMessage('admin.import.export_period_source.'.$source->value, domain: 'admin');
        yield ChoiceField::new('exportPeriodSource', new TranslatableMessage('admin.import.field.export_period_source', domain: 'admin'))
            ->setTranslatableChoices(array_combine(
                array_map(static fn (ImportExportPeriodSource $source): string => $source->value, ImportExportPeriodSource::cases()),
                array_map($periodSourceLabel, ImportExportPeriodSource::cases()),
            ))
            ->setFormType(EnumType::class)
            ->setFormTypeOptions([
                'class' => ImportExportPeriodSource::class,
                'choices' => ImportExportPeriodSource::cases(),
                'choice_label' => $periodSourceLabel,
            ])
            ->hideOnIndex();

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.file', domain: 'admin'));
        yield TextField::new('filePath', new TranslatableMessage('label.import.section.source_file', domain: 'import'))
            ->onlyOnDetail();
        yield TextField::new('rejectFilePath', new TranslatableMessage('admin.import.field.reject_file', domain: 'admin'))
            ->onlyOnDetail();
        yield TextField::new('fileExtension', new TranslatableMessage('import.field.fileExtension', domain: 'import'))
            ->onlyOnDetail();
        yield TextField::new('fileMimeType', new TranslatableMessage('label.mime_type', domain: 'messages'))
            ->onlyOnDetail();
        yield IntegerField::new('fileSize', new TranslatableMessage('label.file_size', domain: 'messages'))
            ->onlyOnDetail();
        yield TextField::new('fileChecksum', new TranslatableMessage('admin.import.field.checksum', domain: 'admin'))
            ->onlyOnDetail();

        yield from $this->formatProfileFields($pageName);

        yield from $this->typeExtensionFields($pageName);

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.metadata', domain: 'admin'));
        yield IdField::new('id')
            ->onlyOnDetail();
        yield DateTimeField::new('updatedAt', new TranslatableMessage('label.updated', domain: 'messages'))
            ->setFormat('dd.MM.yy HH:mm')
            ->onlyOnDetail();
        yield AssociationField::new('createdBy', new TranslatableMessage('label.created_by', domain: 'messages'))
            ->onlyOnDetail();
        yield AssociationField::new('updatedBy', new TranslatableMessage('label.updated_by', domain: 'messages'))
            ->onlyOnDetail();
    }

    /**
     * The format profile of the source file (#1993), only on the detail page.
     *
     * @return iterable<FormField|TextField>
     */
    private function formatProfileFields(string $pageName): iterable
    {
        if (Crud::PAGE_DETAIL !== $pageName) {
            return;
        }
        $import = $this->getContext()?->getEntity()->getInstance();
        if (!$import instanceof Import) {
            return;
        }

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.file_format', domain: 'admin'))
            ->setHelp(new TranslatableMessage('admin.import.format_profile.help', domain: 'admin'));

        $profile = $import->getFormatProfile();
        if (!$profile instanceof ImportFileFormatProfile) {
            yield $this->detailLine('formatProfileMissing', 'admin.import.format_profile.field.profile', $this->trans('admin.import.format_profile.not_recorded'));

            return;
        }

        $lines = [
            'encoding' => $this->trans('admin.import.format_profile.value.encoding', [
                'encoding' => $profile->encoding,
                'bom' => $profile->byteOrderMark ? 'yes' : 'no',
            ]),
            'line_endings' => $this->trans('admin.import.format_profile.value.line_endings', [
                'style' => strtoupper($profile->lineEnding()),
                'crlf' => $profile->recordEndings['crlf'],
                'lf' => $profile->recordEndings['lf'],
                'cr' => $profile->recordEndings['cr'],
                'in_fields' => $profile->lineBreaksInFields,
            ]),
            'quoting' => $this->trans('admin.import.format_profile.value.quoting', [
                'style' => $profile->quoting(),
                'quoted' => $profile->quotedFields,
                'total' => $profile->quotedFields + $profile->unquotedFields,
            ]),
            'records' => $this->trans('admin.import.format_profile.value.records', [
                'records' => $profile->records,
                'multi_line' => $profile->multiLineRecords,
                'max_lines' => $profile->maxLinesPerRecord,
                'longest' => $profile->longestRecord ?? 0,
                'bytes' => $profile->longestRecordBytes,
            ]),
        ];
        $layout = $profile->closureLayout();
        if (null !== $layout) {
            $lines['closure_layout'] = $this->trans('admin.import.format_profile.value.closure_layout', [
                'layout' => $layout,
                'grouped' => $profile->groupedRecords ?? 0,
            ]);
        }
        $lines['columns'] = $this->trans('admin.import.format_profile.value.columns', [
            'columns' => $profile->headerColumns,
            'other' => $profile->recordsWithOtherColumnCount,
        ]);
        $lines['unknown_columns'] = [] === $profile->unknownColumns
            ? $this->trans('admin.import.format_profile.value.no_unknown_columns')
            : implode(', ', $profile->unknownColumns);

        foreach ($lines as $key => $value) {
            yield $this->detailLine('formatProfile_'.$key, 'admin.import.format_profile.field.'.$key, $value);
        }
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function trans(string $key, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, 'admin');
    }

    private function detailLine(string $property, string $labelKey, string $value): TextField
    {
        $escaped = htmlspecialchars($value, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');

        // formatValue() output is rendered unescaped; the value is escaped above.
        return TextField::new($property, new TranslatableMessage($labelKey, domain: 'admin'))
            ->onlyOnDetail()
            ->setVirtual(true)
            ->setSortable(false)
            ->renderAsHtml()
            ->setValue('')
            ->formatValue(static fn (): string => $escaped);
    }

    /**
     * Lines that the extension of the import's type adds to the detail page (`adminDetails()`, #1563), in a
     * fieldset named after the type; nothing for types without lines.
     *
     * @return iterable<FormField|TextField>
     */
    private function typeExtensionFields(string $pageName): iterable
    {
        if (Crud::PAGE_DETAIL !== $pageName) {
            return;
        }
        $import = $this->getContext()?->getEntity()->getInstance();
        $type = $import instanceof Import ? $import->getType() : null;
        if (!$import instanceof Import || !$type instanceof ImportType) {
            return;
        }
        $details = $this->typeExtensions->for($type)?->adminDetails($import) ?? [];
        if ([] === $details) {
            return;
        }

        yield FormField::addFieldset(new TranslatableMessage('import.type.label.'.strtolower($type->value), domain: 'import'));
        foreach ($details as $index => $detail) {
            $value = htmlspecialchars($detail->value, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
            // formatValue() output is rendered unescaped; the value is escaped above.
            yield TextField::new('typeExtensionDetail'.$index, $detail->label)
                ->onlyOnDetail()
                ->setVirtual(true)
                ->setSortable(false)
                ->renderAsHtml()
                ->setValue('')
                ->formatValue(static fn (): string => $value);
        }
    }

    /**
     * An edited export period becomes manual unless the source was explicitly reset to derived.
     * Closure Analytics reads the period as coverage, so the hospital is rebuilt.
     */
    #[\Override]
    public function updateEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        $unitOfWork = $entityManager->getUnitOfWork();
        $unitOfWork->computeChangeSets();
        $changes = $unitOfWork->getEntityChangeSet($entityInstance);
        $periodChanged = isset($changes['exportStartsAt']) || isset($changes['exportEndsAt']);
        if ($periodChanged && !isset($changes['exportPeriodSource'])) {
            $entityInstance->setExportPeriodSource(ImportExportPeriodSource::MANUAL);
        }

        parent::updateEntity($entityManager, $entityInstance);

        $hospitalId = $entityInstance->getHospital()?->getId();
        if (($periodChanged || isset($changes['exportPeriodSource'])) && \is_int($hospitalId)) {
            $this->exportPeriodDeriver->notifyCoverageChanged($hospitalId);
        }
    }

    #[\Override]
    public function deleteEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        try {
            $this->importDeletionService->delete($entityInstance);
        } catch (ImportDeletionRefusedException $refusal) {
            // The removal rolled back; a failed transaction closes the entity manager.
            $this->managerRegistry->resetManager();
            $this->addFlash('danger', $refusal->reason);
        }
    }
}
