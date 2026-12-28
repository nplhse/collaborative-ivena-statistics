<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\User;

use App\Admin\Application\Service\HospitalPermissionLabelFormatter;
use App\Admin\Application\Service\TermsAcceptanceLabelFormatter;
use App\Admin\UI\Http\Controller\Hospital\HospitalAccessGrantCrudController;
use App\Admin\UI\Http\Controller\Hospital\HospitalCrudController;
use App\Allocation\Infrastructure\Repository\HospitalAccessGrantRepository;
use App\Shared\Application\Locale\SupportedLocales;
use App\Shared\Application\Plugin\PluginRoleLabelsInterface;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\Shared\Infrastructure\Doctrine\SortDirections;
use App\Shared\UI\Filter\IdSetFilter;
use App\User\Application\AdministrativeUser\AdministrativeUserService;
use App\User\Application\AdministrativeUser\UserNotDeletableException;
use App\User\Application\Event\UserBecameParticipant;
use App\User\Application\Event\UserRegistered;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use App\User\Infrastructure\Query\UserIdsWithEffectiveRoleQuery;
use App\User\Infrastructure\Security\TwoFactor\TwoFactorReset;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\OrderBy;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FilterCollection;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Config\Option\EA;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Dto\BatchActionDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\BooleanFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\NullFilter;
use EasyCorp\Bundle\EasyAdminBundle\Form\Type\ComparisonType;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGeneratorInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * @extends AbstractCrudController<User>
 */
#[IsGranted('ROLE_ADMIN')]
final class UserCrudController extends AbstractCrudController
{
    private const string RESET_TWO_FACTOR_CSRF_TOKEN_ID = 'admin_user_reset_two_factor';

    public function __construct(
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly AuditContext $auditContext,
        private readonly Security $security,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly AdminUrlGeneratorInterface $adminUrlGenerator,
        private readonly HospitalAccessGrantRepository $hospitalAccessGrantRepository,
        private readonly UserIdsWithEffectiveRoleQuery $userIdsWithEffectiveRole,
        private readonly TwoFactorReset $twoFactorReset,
        private readonly TermsAcceptanceLabelFormatter $termsAcceptanceLabels,
        private readonly AdministrativeUserService $administrativeUsers,
        private readonly PluginRoleLabelsInterface $pluginRoles,
    ) {
    }

    #[\Override]
    public static function getEntityFqcn(): string
    {
        return User::class;
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular(new TranslatableMessage('admin.user.entity.singular', domain: 'admin'))
            ->setEntityLabelInPlural(new TranslatableMessage('admin.user.entity.plural', domain: 'admin'))
            ->setSearchFields(['id', 'username', 'displayName', 'email'])
            ->setDefaultSort(['username' => 'ASC']);
    }

    /**
     * Sorts usernames case-insensitively, like the user list in the frontend; the database
     * collation would put every capitalised name before the lowercase ones.
     */
    #[\Override]
    public function createIndexQueryBuilder(SearchDto $searchDto, EntityDto $entityDto, FieldCollection $fields, FilterCollection $filters): QueryBuilder
    {
        $queryBuilder = parent::createIndexQueryBuilder($searchDto, $entityDto, $fields, $filters);

        // Removed accounts (ADR 052) are listed only with the filter "Removed account".
        if (!\array_key_exists('deletedAt', $searchDto->getAppliedFilters() ?? [])) {
            $queryBuilder->andWhere(\sprintf('%s.deletedAt IS NULL', $queryBuilder->getRootAliases()[0]));
        }

        /** @var list<OrderBy> $orderByParts */
        $orderByParts = $queryBuilder->getDQLPart('orderBy');
        $queryBuilder->resetDQLPart('orderBy');
        foreach ($orderByParts as $orderBy) {
            $parts = $orderBy->getParts();
            if (1 === \count($parts) && 1 === preg_match('/^(\w+)\.username (ASC|DESC)$/i', $parts[0], $match)) {
                $direction = SortDirections::fromString($match[2]);
                $queryBuilder
                    ->addSelect(\sprintf('LOWER(%s.username) AS HIDDEN usernameSort', $match[1]))
                    ->addOrderBy('usernameSort', $direction)
                    ->addOrderBy($match[1].'.username', $direction);

                continue;
            }

            $queryBuilder->add('orderBy', $orderBy, true);
        }

        return $queryBuilder;
    }

    #[\Override]
    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(DateTimeFilter::new('createdAt', new TranslatableMessage('admin.user.field.created_at', domain: 'admin')))
            // From version 1.0 users sign in with their email only (#1355, #1356): find accounts to follow up.
            ->add(BooleanFilter::new('isVerified', new TranslatableMessage('admin.user.field.is_verified', domain: 'admin')))
            ->add(NullFilter::new('deletedAt', new TranslatableMessage('admin.user.filter.removed', domain: 'admin'))->setChoiceLabels(
                new TranslatableMessage('admin.user.filter.removed.no', domain: 'admin'),
                new TranslatableMessage('admin.user.filter.removed.yes', domain: 'admin'),
            ))
            ->add(IdSetFilter::new(
                'participantPermissions',
                new TranslatableMessage('admin.user.filter.participant_permissions', domain: 'admin'),
                fn (): array => ($this->userIdsWithEffectiveRole)(UserRole::PARTICIPANT),
            ));
    }

    #[\Override]
    public function configureActions(Actions $actions): Actions
    {
        return $actions
            ->disable(Action::BATCH_DELETE)
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->add(Crud::PAGE_INDEX, $this->createNewestNonParticipantsAction())
            ->add(Crud::PAGE_DETAIL, $this->createImpersonateAction())
            ->add(Crud::PAGE_DETAIL, $this->createAccessGrantsAction())
            ->add(Crud::PAGE_DETAIL, $this->createOnboardingAction())
            ->add(Crud::PAGE_DETAIL, $this->createResetTwoFactorAction())
            ->add(Crud::PAGE_DETAIL, $this->createRemoveAccountAction())
            ->add(Crud::PAGE_EDIT, Action::INDEX)
            ->add(Crud::PAGE_EDIT, Action::DELETE)
            // A removed account (ADR 052) is not edited again: that could bring personal values back.
            ->update(Crud::PAGE_INDEX, Action::EDIT, static fn (Action $action): Action => $action->displayIf(static fn (User $user): bool => !$user->isDeleted()))
            ->update(Crud::PAGE_DETAIL, Action::EDIT, static fn (Action $action): Action => $action->displayIf(static fn (User $user): bool => !$user->isDeleted()))
            // The hard delete needs the account's history (ADR 052, section 7), so it is offered on one account only.
            ->remove(Crud::PAGE_INDEX, Action::DELETE)
            ->update(Crud::PAGE_DETAIL, Action::DELETE, $this->withUserDeleteVisibility(...))
            ->update(Crud::PAGE_EDIT, Action::DELETE, $this->withUserDeleteVisibility(...));
    }

    #[\Override]
    public function edit(AdminContext $context): KeyValueStore|Response
    {
        $entityInstance = $context->getEntity()->getInstance();
        if ($entityInstance instanceof User && $entityInstance->isDeleted()) {
            throw $this->createAccessDeniedException('A removed account is not edited (ADR 052).');
        }

        return parent::edit($context);
    }

    #[\Override]
    public function delete(AdminContext $context): KeyValueStore|Response
    {
        $csrfToken = $context->getRequest()->request->has('token')
            ? (string) $context->getRequest()->request->get('token')
            : null;
        // EasyAdmin 5.10.1 binds the delete token to the CRUD controller (see AbstractCrudController::delete()).
        if (!$this->isCsrfTokenValid('ea-delete-'.self::class, $csrfToken)) {
            return $this->redirectToRoute($context->getDashboardRouteName());
        }

        $entityInstance = $context->getEntity()->getInstance();
        if (!$entityInstance instanceof User) {
            return $this->redirectBlockedUserDelete();
        }

        if ($this->isCurrentUser($entityInstance)) {
            $this->addFlash('danger', new TranslatableMessage('flash.admin.user.delete.self', domain: 'admin'));

            return $this->redirectToUserIndex();
        }

        if (!$entityInstance->getHospitals()->isEmpty()) {
            return $this->redirectBlockedUserDelete();
        }

        if ([] !== $this->administrativeUsers->history($entityInstance)) {
            $this->addFlash('danger', new TranslatableMessage('flash.admin.user.delete.has_history', domain: 'admin'));

            return $this->redirect($this->adminUrlGenerator
                ->unsetAll()
                ->setController(self::class)
                ->setAction(Action::DETAIL)
                ->setEntityId($entityInstance->getId())
                ->generateUrl());
        }

        try {
            return parent::delete($context);
        } catch (UserNotDeletableException) {
            return $this->redirectBlockedUserDelete();
        }
    }

    /**
     * The hard delete goes through the same service as `app:user:delete`, which also erases what the account left in
     * other tables and in the audit log (ADR 052, section 7).
     *
     * @param User $entityInstance
     */
    #[\Override]
    public function deleteEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        $this->administrativeUsers->delete($entityInstance);
    }

    #[\Override]
    public function batchDelete(AdminContext $context, BatchActionDto $batchActionDto): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('ea-batch-action-'.Action::BATCH_DELETE.'-'.$batchActionDto->getEntityFqcn(), $batchActionDto->getCsrfToken())) {
            return $this->redirectToRoute($context->getDashboardRouteName());
        }

        return $this->redirectBlockedUserDelete();
    }

    private function withUserDeleteVisibility(Action $action): Action
    {
        return $action->displayIf(fn (User $user): bool => $this->canOfferUserDelete($user));
    }

    private function canOfferUserDelete(User $user): bool
    {
        if ($this->isCurrentUser($user)) {
            return false;
        }

        // Accounts with history are removed by pseudonymisation, not deleted (ADR 052, section 7).
        return $user->getHospitals()->isEmpty() && [] === $this->administrativeUsers->history($user);
    }

    private function isCurrentUser(User $user): bool
    {
        $currentUser = $this->security->getUser();

        return $currentUser instanceof User && $user->getId() === $currentUser->getId();
    }

    private function redirectBlockedUserDelete(): RedirectResponse
    {
        $this->addFlash('danger', new TranslatableMessage('flash.admin.user.delete.blocked', domain: 'admin'));

        return $this->redirectToUserIndex();
    }

    private function redirectToUserIndex(): RedirectResponse
    {
        return $this->redirect(
            $this->adminUrlGenerator
                ->setController(self::class)
                ->setAction(Action::INDEX)
                ->unset(EA::ENTITY_ID)
                ->generateUrl(),
        );
    }

    /**
     * Shortcut for reviewing recent registrations: accounts without participant permissions,
     * newest first.
     */
    private function createNewestNonParticipantsAction(): Action
    {
        return Action::new(
            'newestNonParticipants',
            new TranslatableMessage('admin.user.action.newest_non_participants', domain: 'admin'),
            'fas fa-user-clock',
        )
            ->createAsGlobalAction()
            ->linkToUrl(fn (): string => $this->adminUrlGenerator
                ->unsetAll()
                ->setController(self::class)
                ->setAction(Action::INDEX)
                ->set(EA::FILTERS, ['participantPermissions' => '0'])
                ->set(EA::SORT, ['createdAt' => 'DESC'])
                ->generateUrl());
    }

    /**
     * The account's onboarding steps and What's new records (#2476).
     */
    private function createOnboardingAction(): Action
    {
        return Action::new(
            'onboarding',
            new TranslatableMessage('admin.user.action.onboarding', domain: 'admin'),
            'fas fa-shoe-prints',
        )
            ->linkToRoute('app_admin_dashboard_users_onboarding_detail', static fn (User $user): array => ['id' => $user->getId()])
            ->displayIf(static fn (User $user): bool => !$user->isDeleted());
    }

    private function createAccessGrantsAction(): Action
    {
        return Action::new(
            'accessGrants',
            new TranslatableMessage('admin.user.action.access_grants', domain: 'admin'),
            'fas fa-hospital-user',
        )
            ->linkToUrl(fn (User $user): string => $this->adminUrlGenerator
                ->unsetAll()
                ->setController(HospitalAccessGrantCrudController::class)
                ->setAction(Action::INDEX)
                ->set(EA::FILTERS, [
                    'user' => [
                        'comparison' => ComparisonType::EQ,
                        'value' => $user->getId(),
                    ],
                ])
                ->generateUrl());
    }

    /**
     * Switches off two-factor authentication of an account that lost its app and its backup codes (#1357, ADR 040).
     * Not for the own account: administrators switch it off in their settings.
     */
    #[AdminRoute(path: '/{entityId}/reset-two-factor', name: 'reset_two_factor', options: ['methods' => ['POST']])]
    #[IsGranted('IS_AUTHENTICATED_RECENTLY')]
    public function resetTwoFactor(#[MapEntity(id: 'entityId')] User $user, Request $request): RedirectResponse
    {
        if (!$this->isCsrfTokenValid(self::RESET_TWO_FACTOR_CSRF_TOKEN_ID, $request->query->getString('token'))) {
            $this->addFlash('danger', new TranslatableMessage('flash.admin.user.two_factor_reset.invalid_token', domain: 'admin'));
        } elseif ($this->isCurrentUser($user)) {
            throw $this->createAccessDeniedException('Administrators switch off their own two-factor authentication in the settings.');
        } elseif ($this->twoFactorReset->reset($user, TwoFactorReset::INTENT_ADMIN)) {
            $this->addFlash('success', new TranslatableMessage('flash.admin.user.two_factor_reset.done', ['username' => $user->getUserIdentifier()], 'admin'));
        }

        return $this->redirect($this->adminUrlGenerator
            ->unsetAll()
            ->setController(self::class)
            ->setAction(Action::DETAIL)
            ->setEntityId($user->getId())
            ->generateUrl());
    }

    private function createResetTwoFactorAction(): Action
    {
        return Action::new(
            'resetTwoFactor',
            new TranslatableMessage('admin.user.action.reset_two_factor', domain: 'admin'),
            'fas fa-shield-halved',
        )
            ->linkToUrl(fn (User $user): string => $this->adminUrlGenerator
                ->unsetAll()
                ->setController(self::class)
                ->setAction('resetTwoFactor')
                ->setEntityId($user->getId())
                ->set('token', $this->container->get('security.csrf.token_manager')->getToken(self::RESET_TWO_FACTOR_CSRF_TOKEN_ID)->getValue())
                ->generateUrl())
            ->renderAsForm()
            ->askConfirmation(static fn (User $user): TranslatableMessage => new TranslatableMessage(
                'admin.user.action.reset_two_factor.confirm',
                ['username' => $user->getUserIdentifier()],
                'admin',
            ))
            ->displayIf(fn (User $user): bool => $user->isTotpAuthenticationEnabled() && !$this->isCurrentUser($user));
    }

    /**
     * Opens the confirmation page of the account removal (ADR 052). Not for the own account: administrators remove it in
     * their account settings.
     */
    private function createRemoveAccountAction(): Action
    {
        return Action::new(
            'removeAccount',
            new TranslatableMessage('admin.user.action.remove_account', domain: 'admin'),
            'fas fa-user-slash',
        )
            ->linkToUrl(fn (User $user): string => $this->adminUrlGenerator
                ->unsetAll()
                ->setRoute(AccountRemovalController::ROUTE, ['id' => $user->getId()])
                ->generateUrl())
            ->addCssClass('text-danger')
            ->displayIf(fn (User $user): bool => !$user->isDeleted() && !$this->isCurrentUser($user));
    }

    /**
     * Only on the detail page: the template renders a form with a submit button, so the stateless CSRF token is
     * double-submitted (#2572). The dropdown of the index submits forms by script without that token.
     */
    private function createImpersonateAction(): Action
    {
        return Action::new('impersonate', 'label.impersonate', 'fas fa-user-secret')
            ->linkToUrl($this->urlGenerator->generate('app_switch_user'))
            ->setTemplatePath('@Admin/user/impersonate_action.html.twig')
            ->displayIf(function (User $user): bool {
                if (!$user->isEnabled()) {
                    return false;
                }

                if (\in_array(UserRole::ADMIN, $user->getRoles(), true)) {
                    return false;
                }

                $currentUser = $this->security->getUser();
                if (!$currentUser instanceof User) {
                    return false;
                }

                return $user->getId() !== $currentUser->getId();
            });
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.account', domain: 'admin'));
        yield TextField::new('username', new TranslatableMessage('label.username', domain: 'messages'));
        yield TextField::new('displayName', new TranslatableMessage('admin.user.field.display_name', domain: 'admin'))
            ->setHelp(new TranslatableMessage('admin.user.field.display_name_help', domain: 'admin'))
            ->setFormTypeOption('empty_data', '');
        yield TextField::new('email', new TranslatableMessage('label.email', domain: 'user'));
        yield ChoiceField::new('locale', new TranslatableMessage('admin.field.locale', domain: 'admin'))
            ->setTranslatableChoices([
                SupportedLocales::DEFAULT => new TranslatableMessage('locale.english', domain: 'shared'),
                SupportedLocales::GERMAN => new TranslatableMessage('locale.german', domain: 'shared'),
            ])
            ->setRequired(false)
            ->hideOnIndex();
        yield TextField::new('password', new TranslatableMessage('label.password', domain: 'user'))
            ->setFormType(PasswordType::class)
            ->setRequired(Crud::PAGE_NEW === $pageName)
            ->setHelp(new TranslatableMessage('admin.user.field.password_help', domain: 'admin'))
            ->setFormTypeOption('empty_data', '')
            ->setFormTypeOption('mapped', Crud::PAGE_NEW === $pageName)
            ->setFormTypeOption('attr', ['autocomplete' => 'new-password'])
            ->onlyOnForms();

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.permissions', domain: 'admin'));
        yield BooleanField::new('isEnabled', new TranslatableMessage('label.enabled', domain: 'messages'))
            ->setHelp(new TranslatableMessage('help.admin.user.is_enabled', domain: 'admin'))
            ->renderAsSwitch();
        yield BooleanField::new('isVerified', new TranslatableMessage('admin.user.field.is_verified', domain: 'admin'))
            ->hideOnIndex();
        yield BooleanField::new('credentialsExpired', new TranslatableMessage('admin.user.field.credentials_expired', domain: 'admin'))
            ->hideOnIndex();
        yield BooleanField::new('totpAuthenticationEnabled', new TranslatableMessage('admin.user.field.two_factor', domain: 'admin'))
            ->onlyOnDetail();
        yield TextField::new('termsAcceptance', new TranslatableMessage('admin.user.field.terms_acceptance', domain: 'admin'))
            ->onlyOnDetail()
            ->setVirtual(true)
            ->setSortable(false)
            ->renderAsHtml()
            ->setValue('')
            ->formatValue(fn (mixed $_, User $user): string => $this->termsAcceptanceLabels->forUser($user));
        yield DateTimeField::new('createdAt', new TranslatableMessage('admin.user.field.created_at', domain: 'admin'))
            ->setFormat('dd.MM.yyyy HH:mm')
            ->onlyOnIndex();
        yield ChoiceField::new('roles', new TranslatableMessage('admin.user.field.roles', domain: 'admin'))
            ->setTranslatableChoices($this->assignableRoles())
            ->allowMultipleChoices()
            // roles is a JSON column, which PostgreSQL cannot order (#1714).
            ->setSortable(false)
            ->renderAsBadges([
                UserRole::ADMIN => 'danger',
                UserRole::PARTICIPANT => 'warning',
                UserRole::BOARD_MEMBER => 'info',
                UserRole::USER => 'primary',
                UserRole::REVIEW_INDICATIONS => 'secondary',
                UserRole::ENCOUNTER_BETA => 'dark',
                ...array_fill_keys(array_keys($this->pluginRoles->labels()), 'dark'),
            ]);

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.hospitals', domain: 'admin'));
        yield AssociationField::new('hospitals', new TranslatableMessage('admin.user.field.owned_hospitals', domain: 'admin'))
            ->onlyOnDetail()
            ->setSortable(false)
            ->renderAsHtml()
            ->formatValue(fn (mixed $_, User $user): string => $this->formatOwnedHospitalsHtml($user));
        yield TextField::new('accessGrantsSummary', new TranslatableMessage('admin.user.field.access_grants', domain: 'admin'))
            ->onlyOnDetail()
            ->setVirtual(true)
            ->setSortable(false)
            ->renderAsHtml()
            ->setValue('')
            ->formatValue(fn (mixed $_, User $user): string => $this->formatAccessGrantsHtml($user));

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.metadata', domain: 'admin'));
        yield IdField::new('id')
            ->onlyOnDetail();
        yield DateTimeField::new('createdAt', new TranslatableMessage('admin.user.field.created_at', domain: 'admin'))
            ->setFormat('dd.MM.yyyy HH:mm')
            ->onlyOnDetail();
        yield DateTimeField::new('updatedAt', new TranslatableMessage('label.updated', domain: 'messages'))
            ->setFormat('dd.MM.yyyy HH:mm')
            ->onlyOnDetail();
    }

    private function formatOwnedHospitalsHtml(User $user): string
    {
        $parts = [];
        foreach ($user->getHospitals() as $hospital) {
            $hospitalId = $hospital->getId();
            if (null === $hospitalId) {
                continue;
            }

            $url = $this->adminUrlGenerator
                ->unsetAll()
                ->setController(HospitalCrudController::class)
                ->setAction(Action::DETAIL)
                ->setEntityId($hospitalId)
                ->generateUrl();
            $name = htmlspecialchars((string) $hospital->getName(), ENT_QUOTES);
            $parts[] = sprintf('<a href="%s">%s</a>', htmlspecialchars($url, ENT_QUOTES), $name);
        }

        return [] === $parts ? '—' : implode('<br>', $parts);
    }

    private function formatAccessGrantsHtml(User $user): string
    {
        $grants = $this->hospitalAccessGrantRepository->findForUser($user);
        if ([] === $grants) {
            return '—';
        }

        $parts = [];
        foreach ($grants as $grant) {
            $hospital = $grant->getHospital();
            $hospitalId = $hospital?->getId();
            if (null === $hospital || null === $hospitalId) {
                continue;
            }

            $url = $this->adminUrlGenerator
                ->unsetAll()
                ->setController(HospitalCrudController::class)
                ->setAction(Action::DETAIL)
                ->setEntityId($hospitalId)
                ->generateUrl();
            $name = htmlspecialchars((string) $hospital->getName(), ENT_QUOTES);
            $permissions = htmlspecialchars(HospitalPermissionLabelFormatter::formatMask($grant->getPermissions()), ENT_QUOTES);
            $parts[] = sprintf('<a href="%s">%s</a> (%s)', htmlspecialchars($url, ENT_QUOTES), $name, $permissions);
        }

        return [] === $parts ? '—' : implode('<br>', $parts);
    }

    #[\Override]
    public function createEntity(string $entityFqcn): User
    {
        $user = new User();
        $user->setCredentialsExpired(true);
        $user->setIsEnabled(true);

        return $user;
    }

    #[\Override]
    public function persistEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        if (!$entityInstance instanceof User) {
            return;
        }

        $createdAsParticipant = UserRole::containsParticipant($entityInstance->getRoles());
        $this->auditContext->beginIntent('user.admin.created', ['source' => 'easyadmin']);
        try {
            $plainPassword = $entityInstance->getPassword();
            if (null === $plainPassword || '' === $plainPassword) {
                throw new \LogicException('Password must not be empty when creating a user.');
            }

            $entityInstance->setPassword($this->passwordHasher->hashPassword($entityInstance, $plainPassword));

            parent::persistEntity($entityManager, $entityInstance);
        } finally {
            $this->auditContext->endIntent();
        }

        $userId = $entityInstance->getId();
        if (null !== $userId) {
            $this->eventDispatcher->dispatch(new UserRegistered($userId));
            if ($createdAsParticipant) {
                $this->eventDispatcher->dispatch(new UserBecameParticipant($userId));
            }
        }
    }

    #[\Override]
    public function updateEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        if (!$entityInstance instanceof User) {
            return;
        }

        $this->auditContext->beginIntent('user.admin.updated', ['source' => 'easyadmin']);
        try {
            $currentUser = $this->security->getUser();
            if (
                $currentUser instanceof User
                && $entityInstance->getId() === $currentUser->getId()
                && !$entityInstance->isEnabled()
            ) {
                // Discard the in-memory disable before aborting. Rendering the
                // exception page (or any later flush) would otherwise persist it.
                $entityManager->refresh($entityInstance);
                throw new \LogicException('You cannot disable your own account.');
            }

            $this->applyPasswordOnUpdate($entityManager, $entityInstance);

            /** @var list<string> $originalRoles */
            $originalRoles = $entityManager->getUnitOfWork()->getOriginalEntityData($entityInstance)['roles'] ?? [];
            $this->keepRolesOfRemovedPlugins($entityInstance, $originalRoles);
            $becameParticipant = !UserRole::containsParticipant($originalRoles)
                && UserRole::containsParticipant($entityInstance->getRoles());

            parent::updateEntity($entityManager, $entityInstance);
        } finally {
            $this->auditContext->endIntent();
        }

        if ($becameParticipant) {
            $userId = $entityInstance->getId();
            if (null !== $userId) {
                $this->eventDispatcher->dispatch(new UserBecameParticipant($userId));
            }
        }
    }

    /**
     * Roles an admin can assign, in the order of the form.
     *
     * @return array<string, TranslatableInterface> label by role
     */
    private function assignableRoles(): array
    {
        $roles = [];
        foreach (UserRole::ALL as $role) {
            $roles[$role] = new TranslatableMessage('label.user.badge.'.strtolower(substr($role, 5)), domain: 'user');
        }

        return $roles + $this->pluginRoles->labels();
    }

    /**
     * The form drops stored roles it does not offer, so saving a user would take away the role of a plugin that is
     * only removed for a while (#2887).
     *
     * @param list<string> $originalRoles
     */
    private function keepRolesOfRemovedPlugins(User $user, array $originalRoles): void
    {
        $unknown = array_diff($originalRoles, array_keys($this->assignableRoles()));
        if ([] !== $unknown) {
            $user->setRoles(array_values(array_unique([...$user->getRoles(), ...$unknown])));
        }
    }

    private function applyPasswordOnUpdate(EntityManagerInterface $entityManager, User $user): void
    {
        $submitted = $this->submittedPlainPassword();
        $current = $user->getPassword() ?? '';
        $willHashSubmitted = '' !== $submitted && !$this->looksLikePasswordHash($submitted);

        if ($willHashSubmitted) {
            $user->setPassword($this->passwordHasher->hashPassword($user, $submitted));

            return;
        }

        if ($this->looksLikePasswordHash($current)) {
            return;
        }

        $originalData = $entityManager->getUnitOfWork()->getOriginalEntityData($user);
        $originalPassword = $originalData['password'] ?? null;

        if (!\is_string($originalPassword) || '' === $originalPassword) {
            $userId = $user->getId();
            if (null !== $userId) {
                $storedPassword = $entityManager->getConnection()->fetchOne(
                    'SELECT password FROM "user" WHERE id = :id',
                    ['id' => $userId]
                );
                if (\is_string($storedPassword) && '' !== $storedPassword) {
                    $originalPassword = $storedPassword;
                }
            }
        }

        if (\is_string($originalPassword) && '' !== $originalPassword) {
            $user->setPassword($originalPassword);

            return;
        }

        throw new \LogicException('Could not preserve existing password while updating user.');
    }

    private function submittedPlainPassword(): string
    {
        $request = $this->getContext()?->getRequest();
        if (!$request instanceof Request) {
            return '';
        }

        $formData = $request->request->all('User');
        $password = $formData['password'] ?? null;

        return \is_string($password) ? $password : '';
    }

    private function looksLikePasswordHash(string $value): bool
    {
        return str_starts_with($value, '$2y$')
            || str_starts_with($value, '$2a$')
            || str_starts_with($value, '$2b$')
            || str_starts_with($value, '$argon2id$')
            || str_starts_with($value, '$argon2i$');
    }
}
