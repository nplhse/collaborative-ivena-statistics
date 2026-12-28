<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\Hospital;

use App\Admin\Application\Service\HospitalPermissionLabelFormatter;
use App\Admin\Application\Service\TermsAcceptanceLabelFormatter;
use App\Admin\UI\Filter\ImportCycleStatusFilter;
use App\Admin\UI\Filter\NullableChoiceFilter;
use App\Admin\UI\Http\Controller\Engagement\MonthlyReminderDispatchCrudController;
use App\Admin\UI\Http\Controller\TranslatedEnumChoices;
use App\Admin\UI\Http\Controller\User\UserCrudController;
use App\Allocation\Application\Hospital\HospitalRelationNotifier;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Domain\Enum\HospitalSize;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Allocation\Domain\HospitalPermissionMask;
use App\Allocation\Infrastructure\Doctrine\OriginalEntityUser;
use App\Engagement\Application\Dto\MonthlyReminderTrigger;
use App\Engagement\Application\MonthlyReminderSender;
use App\Import\Application\Cycle\ImportCycleAssessment;
use App\Import\Application\Cycle\ImportCycleMonitor;
use App\Import\Application\Cycle\ImportCycleStatus;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\Option\EA;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\NumberField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\BooleanFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\NumericFilter;
use EasyCorp\Bundle\EasyAdminBundle\Form\Type\ComparisonType;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @extends AbstractCrudController<Hospital>
 */
#[IsGranted('ROLE_ADMIN')]
final class HospitalCrudController extends AbstractCrudController
{
    public function __construct(
        private readonly AuditContext $auditContext,
        private readonly TranslatorInterface $translator,
        private readonly AdminUrlGenerator $adminUrlGenerator,
        private readonly HospitalRelationNotifier $hospitalRelationNotifier,
        private readonly TermsAcceptanceLabelFormatter $termsAcceptanceLabels,
        private readonly ImportCycleMonitor $importCycles,
    ) {
    }

    #[\Override]
    public static function getEntityFqcn(): string
    {
        return Hospital::class;
    }

    #[\Override]
    public function persistEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        $this->auditContext->beginIntent('hospital.admin.created', ['source' => 'easyadmin']);
        try {
            parent::persistEntity($entityManager, $entityInstance);
        } finally {
            $this->auditContext->endIntent();
        }

        $this->hospitalRelationNotifier->ownershipChanged(null, $entityInstance->getOwner(), $entityInstance);
    }

    #[\Override]
    public function updateEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        $previousOwner = OriginalEntityUser::from($entityManager, $entityInstance, 'owner');

        $this->auditContext->beginIntent('hospital.admin.updated', ['source' => 'easyadmin']);
        try {
            parent::updateEntity($entityManager, $entityInstance);
        } finally {
            $this->auditContext->endIntent();
        }

        $this->hospitalRelationNotifier->ownershipChanged($previousOwner, $entityInstance->getOwner(), $entityInstance);
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular(new TranslatableMessage('admin.hospital.entity.singular', domain: 'admin'))
            ->setEntityLabelInPlural(new TranslatableMessage('admin.hospital.entity.plural', domain: 'admin'))
            ->setSearchFields(['id', 'name'])
            ->setDefaultSort(['name' => 'ASC']);
    }

    #[\Override]
    public function configureFilters(Filters $filters): Filters
    {
        // Find hospitals whose owner has not chosen a rhythm yet, and hospitals by import cycle status (ADR 051).
        return $filters
            ->add(EntityFilter::new('dispatchArea', new TranslatableMessage('admin.dispatch_area.entity.singular', domain: 'admin')))
            ->add(EntityFilter::new('state', new TranslatableMessage('label.state', domain: 'messages')))
            ->add(ChoiceFilter::new('tier', new TranslatableMessage('label.tier', domain: 'messages'))->setTranslatableChoices(TranslatedEnumChoices::choices(HospitalTier::cases(), static fn (HospitalTier $case): string => 'hospital.badge.tier.'.$case->value, 'allocation')))
            ->add(ChoiceFilter::new('size', new TranslatableMessage('label.hospital_size', domain: 'messages'))->setTranslatableChoices(TranslatedEnumChoices::choices(HospitalSize::cases(), static fn (HospitalSize $case): string => 'hospital.badge.size.'.$case->value, 'allocation')))
            ->add(ChoiceFilter::new('location', new TranslatableMessage('label.location', domain: 'messages'))->setTranslatableChoices(TranslatedEnumChoices::choices(HospitalLocation::cases(), static fn (HospitalLocation $case): string => 'hospital.badge.location.'.$case->value, 'allocation')))
            ->add(NumericFilter::new('beds', new TranslatableMessage('label.hospital_beds', domain: 'messages')))
            ->add(EntityFilter::new('owner', new TranslatableMessage('admin.hospital.field.owner', domain: 'admin'))->autocomplete())
            ->add(BooleanFilter::new('isParticipating', new TranslatableMessage('label.is_participating', domain: 'messages')))
            ->add(DateTimeFilter::new('participatingSince', new TranslatableMessage('label.participating_since', domain: 'messages')))
            ->add(NullableChoiceFilter::new(
                'submissionRhythm',
                new TranslatableMessage('admin.hospital.field.submission_rhythm', domain: 'admin'),
                TranslatedEnumChoices::choices(SubmissionRhythm::cases(), $this->submissionRhythmKey(...), 'allocation')
                    + [NullableChoiceFilter::NONE => new TranslatableMessage('hospital.submission_rhythm.not_chosen', domain: 'allocation')],
            ))
            ->add(ImportCycleStatusFilter::new(
                'uploadCycle',
                new TranslatableMessage('admin.hospital.filter.upload_cycle', domain: 'admin'),
                [
                    ImportCycleStatus::OnTrack->value => new TranslatableMessage('admin.hospital.upload_cycle.on_track', domain: 'admin'),
                    ImportCycleStatus::Delayed->value => new TranslatableMessage('admin.hospital.upload_cycle.status.delayed', domain: 'admin'),
                    ImportCycleStatus::Late->value => new TranslatableMessage('admin.hospital.upload_cycle.status.late', domain: 'admin'),
                    ImportCycleStatusFilter::NONE => new TranslatableMessage('admin.hospital.upload_cycle.status.none', domain: 'admin'),
                ],
                fn (): array => array_map(static fn (ImportCycleAssessment $assessment): string => $assessment->status()->value, $this->importCycles->assessments()),
            ));
    }

    #[\Override]
    public function configureActions(Actions $actions): Actions
    {
        $sendReminder = Action::new(
            'sendMonthlyReminder',
            new TranslatableMessage('admin.hospital.action.send_reminder', domain: 'admin'),
            'fas fa-envelope',
        )
            // A new request id per rendered action: a repeated submission of the same action sends nothing new.
            ->linkToUrl(fn (Hospital $hospital): string => $this->adminUrlGenerator
                ->setController(self::class)
                ->setAction('sendMonthlyReminder')
                ->setEntityId($hospital->getId())
                ->set('requestId', Uuid::v4()->toRfc4122())
                ->set('token', $this->container->get('security.csrf.token_manager')->getToken(MonthlyReminderDispatchCrudController::SEND_REMINDER_CSRF_TOKEN_ID)->getValue())
                ->generateUrl())
            ->renderAsForm()
            ->displayIf(static fn (Hospital $hospital): bool => $hospital->isParticipating() && $hospital->getOwner() instanceof User)
            ->askConfirmation(MonthlyReminderDispatchCrudController::sendReminderConfirmation(...));

        $reminderHistory = Action::new(
            'reminderHistory',
            new TranslatableMessage('admin.hospital.action.reminder_history', domain: 'admin'),
            'fas fa-clock-rotate-left',
        )
            ->linkToUrl(fn (Hospital $hospital): string => $this->adminUrlGenerator
                ->unsetAll()
                ->setController(MonthlyReminderDispatchCrudController::class)
                ->setAction(Action::INDEX)
                ->set(EA::FILTERS, [
                    'hospital' => [
                        'comparison' => ComparisonType::EQ,
                        'value' => $hospital->getId(),
                    ],
                ])
                ->generateUrl());

        return $actions
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->add(Crud::PAGE_EDIT, Action::INDEX)
            ->add(Crud::PAGE_DETAIL, $sendReminder)
            ->add(Crud::PAGE_DETAIL, $reminderHistory);
    }

    #[AdminRoute(path: '/{entityId}/send-monthly-reminder', name: 'send_monthly_reminder', options: ['methods' => ['POST']])]
    public function sendMonthlyReminder(
        #[MapEntity(id: 'entityId')] Hospital $hospital,
        MonthlyReminderSender $monthlyReminderSender,
        Request $request,
    ): RedirectResponse {
        $requestId = $request->query->getString('requestId');
        $requestId = Uuid::isValid($requestId) ? $requestId : null;
        if (!$this->isCsrfTokenValid(MonthlyReminderDispatchCrudController::SEND_REMINDER_CSRF_TOKEN_ID, $request->query->getString('token'))) {
            $this->addFlash('danger', new TranslatableMessage('flash.admin.hospital.reminder.invalid_token', domain: 'admin'));
        } else {
            $errors = $monthlyReminderSender->sendForHospital($hospital, MonthlyReminderTrigger::Admin, requestId: $requestId);
            if ([] === $errors) {
                $this->addFlash('success', new TranslatableMessage('flash.admin.hospital.reminder.sent', domain: 'admin'));
            } else {
                $this->addFlash('error', $this->translator->trans($errors[0], [], 'engagement'));
            }
        }

        return $this->redirect(
            $this->adminUrlGenerator
                ->setController(self::class)
                ->setAction(Action::DETAIL)
                ->setEntityId($hospital->getId())
                ->generateUrl(),
        );
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.identity', domain: 'admin'));
        yield TextField::new('name', new TranslatableMessage('label.name', domain: 'messages'));
        yield AssociationField::new('owner', new TranslatableMessage('admin.hospital.field.owner', domain: 'admin'))
            ->setSortProperty('username');
        yield AssociationField::new('dispatchArea', new TranslatableMessage('admin.dispatch_area.entity.singular', domain: 'admin'))
            ->setSortProperty('name');
        yield AssociationField::new('state', new TranslatableMessage('label.state', domain: 'messages'))
            ->setSortProperty('name');

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.address', domain: 'admin'));
        yield TextField::new('address.street', new TranslatableMessage('label.address.street', domain: 'messages'))
            ->hideOnIndex();
        yield TextField::new('address.postalCode', new TranslatableMessage('label.address.postal_code', domain: 'messages'))
            ->hideOnIndex();
        yield TextField::new('address.city', new TranslatableMessage('label.address.city', domain: 'messages'))
            ->hideOnIndex();
        yield TextField::new('address.state', new TranslatableMessage('label.state', domain: 'messages'))
            ->hideOnIndex();
        yield TextField::new('address.country', new TranslatableMessage('label.address.country', domain: 'messages'))
            ->hideOnIndex();

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.classification', domain: 'admin'));
        yield TranslatedEnumChoices::field('location', new TranslatableMessage('label.location', domain: 'messages'), HospitalLocation::class, static fn (HospitalLocation $case): string => 'hospital.badge.location.'.$case->value, 'allocation')
            ->hideOnIndex();
        yield TranslatedEnumChoices::field('tier', new TranslatableMessage('label.tier', domain: 'messages'), HospitalTier::class, static fn (HospitalTier $case): string => 'hospital.badge.tier.'.$case->value, 'allocation')
            ->hideOnIndex();
        yield TranslatedEnumChoices::field('size', new TranslatableMessage('label.hospital_size', domain: 'messages'), HospitalSize::class, static fn (HospitalSize $case): string => 'hospital.badge.size.'.$case->value, 'allocation')
            ->hideOnIndex();
        yield IntegerField::new('beds', new TranslatableMessage('label.hospital_beds', domain: 'messages'))
            ->hideOnIndex();
        yield NumberField::new('latitude', new TranslatableMessage('admin.hospital.field.latitude', domain: 'admin'))
            ->hideOnIndex();
        yield NumberField::new('longitude', new TranslatableMessage('admin.hospital.field.longitude', domain: 'admin'))
            ->hideOnIndex();

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.participation', domain: 'admin'));
        yield BooleanField::new('isParticipating', new TranslatableMessage('label.is_participating', domain: 'messages'));
        yield TranslatedEnumChoices::field('submissionRhythm', new TranslatableMessage('admin.hospital.field.submission_rhythm', domain: 'admin'), SubmissionRhythm::class, static fn (SubmissionRhythm $rhythm): string => 'hospital.submission_rhythm.choice.'.$rhythm->value, 'allocation')
            ->onlyOnForms()
            ->setRequired(false)
            ->setFormTypeOption('placeholder', new TranslatableMessage('hospital.submission_rhythm.not_chosen', domain: 'allocation'));
        yield TextField::new('submissionRhythmLabel', new TranslatableMessage('admin.hospital.field.submission_rhythm', domain: 'admin'))
            ->hideOnForm()
            ->setVirtual(true)
            ->setSortable(false)
            ->renderAsHtml()
            ->setValue('')
            ->formatValue(fn (mixed $_, Hospital $hospital): string => $this->formatSubmissionRhythmHtml($hospital, Crud::PAGE_DETAIL === $pageName));
        yield TextField::new('uploadCycle', new TranslatableMessage('admin.hospital.field.upload_cycle', domain: 'admin'))
            ->hideOnForm()
            ->setVirtual(true)
            ->setSortable(false)
            ->renderAsHtml()
            ->setValue('')
            ->formatValue(fn (mixed $_, Hospital $hospital): string => $this->formatUploadCycleHtml($hospital, Crud::PAGE_DETAIL === $pageName));
        // Detail page: one row each for the parts the list only shows as a tooltip (ADR 051).
        foreach (['lastImport' => 'admin.hospital.field.last_import', 'cycleDeadlines' => 'admin.hospital.field.cycle_deadlines', 'observedCycle' => 'admin.hospital.field.observed_cycle'] as $property => $label) {
            yield TextField::new($property, new TranslatableMessage($label, domain: 'admin'))
                ->onlyOnDetail()
                ->setVirtual(true)
                ->renderAsHtml()
                ->setValue('')
                ->formatValue(fn (mixed $_, Hospital $hospital): string => $this->formatCycleDetail($hospital, $property));
        }
        yield DateTimeField::new('participatingSince', new TranslatableMessage('label.participating_since', domain: 'messages'))
            ->setFormat('dd.MM.yyyy HH:mm')
            ->hideOnIndex();

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.access', domain: 'admin'));
        yield AssociationField::new('accessGrants', new TranslatableMessage('admin.user.field.access_grants', domain: 'admin'))
            ->onlyOnDetail()
            ->setSortable(false)
            ->renderAsHtml()
            ->formatValue(fn (mixed $_, Hospital $hospital): string => $this->formatAccessGrantsHtml($hospital));

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.metadata', domain: 'admin'));
        yield IdField::new('id')
            ->onlyOnDetail();
        yield DateTimeField::new('createdAt', new TranslatableMessage('label.created', domain: 'messages'))
            ->setFormat('dd.MM.yyyy HH:mm')
            ->onlyOnDetail();
        yield DateTimeField::new('updatedAt', new TranslatableMessage('label.updated', domain: 'messages'))
            ->setFormat('dd.MM.yyyy HH:mm')
            ->onlyOnDetail();
        yield AssociationField::new('createdBy', new TranslatableMessage('label.created_by', domain: 'messages'))
            ->onlyOnDetail();
        yield AssociationField::new('updatedBy', new TranslatableMessage('label.updated_by', domain: 'messages'))
            ->onlyOnDetail();
    }

    private function submissionRhythmKey(SubmissionRhythm $rhythm): string
    {
        return 'hospital.submission_rhythm.'.$rhythm->value;
    }

    /**
     * The chosen rhythm; "not chosen" is a grey badge for participating hospitals, with the consequence on the
     * detail page (ADR 051).
     */
    private function formatSubmissionRhythmHtml(Hospital $hospital, bool $withHint): string
    {
        $rhythm = $hospital->getSubmissionRhythm();
        if ($rhythm instanceof SubmissionRhythm) {
            return htmlspecialchars($this->translator->trans($this->submissionRhythmKey($rhythm), [], 'allocation'), \ENT_QUOTES);
        }

        if (!$hospital->isParticipating()) {
            // A non-empty value, otherwise EasyAdmin shows its "empty" badge.
            return '<span class="text-muted">—</span>';
        }

        $hint = htmlspecialchars($this->translator->trans('admin.hospital.submission_rhythm.not_chosen_hint', [], 'admin'), \ENT_QUOTES);
        $badge = \sprintf(
            '<span class="badge badge-secondary" title="%s">%s</span>',
            $hint,
            htmlspecialchars($this->translator->trans('hospital.submission_rhythm.not_chosen', [], 'allocation'), \ENT_QUOTES),
        );

        return $withHint ? \sprintf('%s <span class="text-muted small">%s</span>', $badge, $hint) : $badge;
    }

    /**
     * Badge for the allocation import cycle of a participating hospital, judged by its chosen rhythm or its own
     * history (#770, ADR 051).
     */
    private function formatUploadCycleHtml(Hospital $hospital, bool $withDetails): string
    {
        $hospitalId = $hospital->getId();
        if (null === $hospitalId || !$hospital->isParticipating()) {
            // A non-empty value, otherwise EasyAdmin shows its "empty" badge.
            return '<span class="text-muted">—</span>';
        }

        $assessment = $this->importCycles->assessment($hospitalId);
        if (!$assessment instanceof ImportCycleAssessment) {
            return $hospital->getSubmissionRhythm() instanceof SubmissionRhythm
                ? $this->uploadCycleBadge('secondary', 'admin.hospital.upload_cycle.no_import', [], 'admin.hospital.upload_cycle.no_import_hint', [], $withDetails)
                : $this->uploadCycleBadge('secondary', 'admin.hospital.upload_cycle.no_cycle', [], 'admin.hospital.upload_cycle.no_cycle_hint', [], $withDetails);
        }

        $days = ['days' => $assessment->daysSinceLastImport];
        [$hintKey, $hint] = $this->uploadCycleHint($assessment);

        return match ($assessment->status()) {
            ImportCycleStatus::OnTrack => $this->uploadCycleBadge('success', 'admin.hospital.upload_cycle.on_track', $days, $hintKey, $hint, false),
            ImportCycleStatus::Delayed => $this->uploadCycleBadge('warning', 'admin.hospital.upload_cycle.delayed', $days, $hintKey, $hint, false),
            ImportCycleStatus::Late => $this->uploadCycleBadge('danger', 'admin.hospital.upload_cycle.late', $days, $hintKey, $hint, false),
        };
    }

    /**
     * One detail row of the import cycle: days since the last import, the deadlines and where they come from, or the
     * observed cycle; a dash without an assessment.
     */
    private function formatCycleDetail(Hospital $hospital, string $part): string
    {
        $hospitalId = $hospital->getId();
        $assessment = null === $hospitalId || !$hospital->isParticipating() ? null : $this->importCycles->assessment($hospitalId);
        if (!$assessment instanceof ImportCycleAssessment) {
            return '<span class="text-muted">—</span>';
        }

        $text = match ($part) {
            'lastImport' => $this->translator->trans('admin.hospital.upload_cycle.days_ago', ['days' => $assessment->daysSinceLastImport], 'admin'),
            'cycleDeadlines' => $assessment->chosenRhythm instanceof SubmissionRhythm
                ? $this->translator->trans('admin.hospital.upload_cycle.deadlines_chosen', ['delayed' => $assessment->delayedAfterDays, 'late' => $assessment->overdueAfterDays], 'admin')
                : $this->translator->trans('admin.hospital.upload_cycle.deadlines_derived', ['cycle' => $assessment->expectedCycleDays, 'delayed' => $assessment->delayedAfterDays, 'late' => $assessment->overdueAfterDays], 'admin'),
            default => null === $assessment->observedCycleDays
                ? $this->translator->trans('admin.hospital.upload_cycle.no_cycle', [], 'admin')
                : $this->translator->trans('admin.hospital.upload_cycle.observed', ['days' => $assessment->observedCycleDays], 'admin'),
        };

        return htmlspecialchars($text, \ENT_QUOTES);
    }

    /**
     * Tooltip: the usual cycle when it is derived; with a chosen rhythm the rhythm and the observed cycle as a
     * plausibility hint ("chosen: quarterly, observed: about every 30 days", ADR 051).
     *
     * @return array{string, array<string, int|string>}
     */
    private function uploadCycleHint(ImportCycleAssessment $assessment): array
    {
        if (!$assessment->chosenRhythm instanceof SubmissionRhythm) {
            return ['admin.hospital.upload_cycle.hint', ['days' => $assessment->daysSinceLastImport, 'cycle' => $assessment->expectedCycleDays]];
        }

        $parameters = [
            'days' => $assessment->daysSinceLastImport,
            'rhythm' => mb_strtolower($this->translator->trans($this->submissionRhythmKey($assessment->chosenRhythm), [], 'allocation')),
        ];
        if (null === $assessment->observedCycleDays) {
            return ['admin.hospital.upload_cycle.hint_chosen_no_observed', $parameters];
        }

        return ['admin.hospital.upload_cycle.hint_chosen', $parameters + ['observed' => $assessment->observedCycleDays]];
    }

    /**
     * @param array<string, int>        $labelParameters
     * @param array<string, int|string> $hintParameters
     */
    private function uploadCycleBadge(string $variant, string $label, array $labelParameters, string $hint, array $hintParameters, bool $withDetails): string
    {
        $hintText = htmlspecialchars($this->translator->trans($hint, $hintParameters, 'admin'), \ENT_QUOTES);
        $badge = \sprintf(
            '<span class="badge badge-%s" title="%s">%s</span>',
            $variant,
            $hintText,
            htmlspecialchars($this->translator->trans($label, $labelParameters, 'admin'), \ENT_QUOTES),
        );

        // The list shows the status only; the detail page explains a missing assessment below the badge, the rest
        // has rows of its own (formatCycleDetail()).
        return $withDetails ? \sprintf('%s<br><span class="text-muted small">%s</span>', $badge, $hintText) : $badge;
    }

    private function formatAccessGrantsHtml(Hospital $hospital): string
    {
        $parts = [];
        $users = [];
        foreach ($hospital->getAccessGrants() as $grant) {
            $user = $grant->getUser();
            $userId = $user?->getId();
            if (null === $user || null === $userId) {
                continue;
            }

            $url = $this->adminUrlGenerator
                ->unsetAll()
                ->setController(UserCrudController::class)
                ->setAction(Action::DETAIL)
                ->setEntityId($userId)
                ->generateUrl();
            $name = htmlspecialchars((string) $user->getUsername(), ENT_QUOTES);
            $permissions = htmlspecialchars(HospitalPermissionLabelFormatter::formatMask($grant->getPermissions()), ENT_QUOTES);
            // Terms of use accepted by each person with access (#1564); the upload authority for those who may import (#1565).
            $terms = $this->termsAcceptanceLabels->forUser($user);
            $authority = HospitalPermissionMask::has($grant->getPermissions(), HospitalPermission::Import)
                ? ' · '.$this->termsAcceptanceLabels->uploadAuthorityFor($user, $hospital)
                : '';
            $parts[] = sprintf('<a href="%s">%s</a> (%s) · %s%s', htmlspecialchars($url, ENT_QUOTES), $name, $permissions, $terms, $authority);
            $users[] = $user;
        }

        // The owner may import as well; their upload authority stands first (#1565).
        $owner = $hospital->getOwner();
        if ($owner instanceof User) {
            array_unshift($parts, sprintf(
                '%s: %s · %s',
                htmlspecialchars($this->translator->trans('admin.hospital.field.owner', [], 'admin'), ENT_QUOTES),
                htmlspecialchars((string) $owner->getUsername(), ENT_QUOTES),
                $this->termsAcceptanceLabels->uploadAuthorityFor($owner, $hospital),
            ));
        }

        if ([] === $parts) {
            return '—';
        }

        $summary = $this->termsAcceptanceLabels->currentVersionSummary($users);

        return (null === $summary ? '' : $summary.'<br>').implode('<br>', $parts);
    }
}
