<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\Engagement;

use App\Admin\UI\Http\Controller\TranslatedEnumChoices;
use App\Allocation\Domain\Entity\Hospital;
use App\Engagement\Application\Dto\MonthlyReminderTrigger;
use App\Engagement\Application\MonthlyReminderSender;
use App\Engagement\Domain\Entity\MonthlyReminderDispatch;
use App\Engagement\Domain\Enum\MonthlyReminderDispatchStatus;
use App\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use EasyCorp\Bundle\EasyAdminBundle\Twig\Component\Option\BadgeVariant;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @extends AbstractCrudController<MonthlyReminderDispatch>
 */
#[IsGranted('ROLE_ADMIN')]
final class MonthlyReminderDispatchCrudController extends AbstractCrudController
{
    /** Shared with the hospital detail page: both send the reminder by hand (#2507). */
    public const string SEND_REMINDER_CSRF_TOKEN_ID = 'admin_send_monthly_reminder';

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly AdminUrlGenerator $adminUrlGenerator,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[\Override]
    public static function getEntityFqcn(): string
    {
        return MonthlyReminderDispatch::class;
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular(new TranslatableMessage('admin.monthly_reminder_dispatch.entity.singular', domain: 'admin'))
            ->setEntityLabelInPlural(new TranslatableMessage('admin.monthly_reminder_dispatch.entity.plural', domain: 'admin'))
            ->setPageTitle(Crud::PAGE_INDEX, new TranslatableMessage('ops.reminder_dispatch.title', domain: 'admin'))
            ->setSearchFields(['reportingPeriod', 'trigger', 'hospital.name'])
            ->setDefaultSort(['sentAt' => 'DESC', 'id' => 'DESC']);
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
            ->linkToUrl(fn (MonthlyReminderDispatch $dispatch): string => $this->adminUrlGenerator
                ->setController(self::class)
                ->setAction('sendMonthlyReminder')
                ->setEntityId($dispatch->getId())
                ->set('requestId', Uuid::v4()->toRfc4122())
                ->set('token', $this->container->get('security.csrf.token_manager')->getToken(self::SEND_REMINDER_CSRF_TOKEN_ID)->getValue())
                ->generateUrl())
            ->renderAsForm()
            ->displayIf(static function (MonthlyReminderDispatch $dispatch): bool {
                $hospital = $dispatch->getHospital();

                return $hospital->isParticipating() && $hospital->getOwner() instanceof User;
            })
            ->askConfirmation(static fn (MonthlyReminderDispatch $dispatch): TranslatableMessage|bool => self::sendReminderConfirmation($dispatch->getHospital()));

        return $actions
            ->disable(Action::NEW, Action::EDIT, Action::DELETE, Action::BATCH_DELETE)
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->add(Crud::PAGE_INDEX, $sendReminder)
            ->add(Crud::PAGE_DETAIL, $sendReminder);
    }

    /**
     * Names the hospital and the owner who receives the reminder; shared with the hospital detail page.
     * Without an owner the action is hidden, so the generic message is only a fallback.
     */
    public static function sendReminderConfirmation(Hospital $hospital): TranslatableMessage|bool
    {
        $owner = $hospital->getOwner();
        if (!$owner instanceof User) {
            return true;
        }

        return new TranslatableMessage('admin.hospital.action.send_reminder.confirm', [
            'hospital' => (string) $hospital->getName(),
            'owner' => $owner->getDisplayName() ?? (string) $owner->getUsername(),
        ], 'admin');
    }

    #[AdminRoute(path: '/{entityId}/send-monthly-reminder', name: 'send_monthly_reminder', options: ['methods' => ['POST']])]
    public function sendMonthlyReminder(
        #[MapEntity(id: 'entityId')] MonthlyReminderDispatch $dispatch,
        MonthlyReminderSender $monthlyReminderSender,
        Request $request,
    ): RedirectResponse {
        $requestId = $request->query->getString('requestId');
        $requestId = Uuid::isValid($requestId) ? $requestId : null;
        $hospital = $dispatch->getHospital();
        if (!$this->isCsrfTokenValid(self::SEND_REMINDER_CSRF_TOKEN_ID, $request->query->getString('token'))) {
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
                ->setEntityId($dispatch->getId())
                ->generateUrl(),
        );
    }

    #[\Override]
    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(EntityFilter::new('hospital', new TranslatableMessage('admin.hospital.entity.singular', domain: 'admin')))
            ->add(ChoiceFilter::new('trigger', new TranslatableMessage('admin.job_run.field.trigger', domain: 'admin'))->setTranslatableChoices($this->triggerChoices()))
            ->add(ChoiceFilter::new('status', new TranslatableMessage('label.status', domain: 'messages'))->setTranslatableChoices($this->statusChoices()))
            ->add(DateTimeFilter::new('sentAt', new TranslatableMessage('admin.monthly_reminder_dispatch.field.queued_at', domain: 'admin')));
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.dispatch', domain: 'admin'));
        yield AssociationField::new('hospital', new TranslatableMessage('admin.hospital.entity.singular', domain: 'admin'));
        yield TextField::new('reportingPeriod', new TranslatableMessage('admin.monthly_reminder_dispatch.field.reporting_period', domain: 'admin'));
        yield ChoiceField::new('trigger', new TranslatableMessage('admin.job_run.field.trigger', domain: 'admin'))
            ->setTranslatableChoices($this->triggerChoices())
            ->renderAsBadges([
                MonthlyReminderTrigger::Scheduler->value => 'primary',
                MonthlyReminderTrigger::Admin->value => 'warning',
                MonthlyReminderTrigger::Cli->value => 'secondary',
            ]);
        yield ChoiceField::new('status', new TranslatableMessage('label.status', domain: 'messages'))
            ->setTranslatableChoices($this->statusChoices())
            ->renderAsBadges([
                MonthlyReminderDispatchStatus::Queued->value => 'info',
                MonthlyReminderDispatchStatus::Sent->value => 'success',
                MonthlyReminderDispatchStatus::Failed->value => 'danger',
            ])
            ->setBadgeVariant(BadgeVariant::Dot);
        // The dispatch keeps the account id (ADR 052, section 10): the current username, or the removed account with id.
        // EasyAdmin prints the formatted value as markup, so it is escaped here (#1688, #2511).
        yield TextField::new('recipient', new TranslatableMessage('admin.monthly_reminder_dispatch.field.recipient', domain: 'admin'))
            ->setVirtual(true)
            ->setValue('')
            ->hideOnIndex()
            ->formatValue(fn (mixed $_, MonthlyReminderDispatch $dispatch): string => htmlspecialchars($this->recipientLabel($dispatch->getRecipientId()), \ENT_QUOTES));

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.metadata', domain: 'admin'));
        yield IdField::new('id')
            ->onlyOnDetail();
        yield DateTimeField::new('sentAt', new TranslatableMessage('admin.monthly_reminder_dispatch.field.queued_at', domain: 'admin'))
            ->setFormat('dd.MM.yyyy HH:mm');
        yield DateTimeField::new('deliveredAt', new TranslatableMessage('admin.monthly_reminder_dispatch.field.delivered_at', domain: 'admin'))
            ->setFormat('dd.MM.yyyy HH:mm')
            ->onlyOnDetail();
        yield TextareaField::new('failureReason', new TranslatableMessage('kpi.failed_imports.reason', domain: 'admin'))
            ->onlyOnDetail()
            ->renderAsHtml(false);
    }

    /**
     * @return array<string, TranslatableMessage>
     */
    private function triggerChoices(): array
    {
        return TranslatedEnumChoices::choices(MonthlyReminderTrigger::cases(), static fn (MonthlyReminderTrigger $trigger): string => 'admin.monthly_reminder_dispatch.trigger.'.$trigger->value, 'admin');
    }

    /**
     * @return array<string, TranslatableMessage>
     */
    private function statusChoices(): array
    {
        return TranslatedEnumChoices::choices(MonthlyReminderDispatchStatus::cases(), static fn (MonthlyReminderDispatchStatus $status): string => 'admin.monthly_reminder_dispatch.status.'.$status->value, 'admin');
    }

    private function recipientLabel(?int $recipientId): string
    {
        if (null === $recipientId) {
            return '—';
        }

        $user = $this->entityManager->find(User::class, $recipientId);
        if (!$user instanceof User || $user->isDeleted()) {
            return $this->translator->trans('audit.timeline.deleted_user', ['id' => $recipientId], 'admin');
        }

        return (string) $user->getUsername();
    }
}
