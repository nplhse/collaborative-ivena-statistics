<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller;

use App\Admin\Application\Service\Messenger\MessengerMonitoringPeriod;
use App\Admin\Application\Service\Messenger\MessengerMonitoringService;
use App\Admin\Application\Service\OperationalDashboardService;
use App\Admin\Infrastructure\Repository\MessengerStatsRepository;
use App\Admin\UI\Http\Controller\Allocation\AllocationCrudController;
use App\Admin\UI\Http\Controller\Assignment\AssignmentCrudController;
use App\Admin\UI\Http\Controller\Blog\PostCategoryCrudController;
use App\Admin\UI\Http\Controller\Blog\PostCommentCrudController;
use App\Admin\UI\Http\Controller\Blog\PostCrudController;
use App\Admin\UI\Http\Controller\Blog\PostTagCrudController;
use App\Admin\UI\Http\Controller\Consent\CookieConsentCrudController;
use App\Admin\UI\Http\Controller\Department\DepartmentCrudController;
use App\Admin\UI\Http\Controller\DispatchArea\DispatchAreaCrudController;
use App\Admin\UI\Http\Controller\DispatchArea\DistrictCrudController;
use App\Admin\UI\Http\Controller\Engagement\MonthlyReminderDispatchCrudController;
use App\Admin\UI\Http\Controller\Feedback\FeedbackCrudController;
use App\Admin\UI\Http\Controller\Feedback\FeedbackQuarantineCrudController;
use App\Admin\UI\Http\Controller\Hospital\HospitalAccessGrantCrudController;
use App\Admin\UI\Http\Controller\Hospital\HospitalAssignmentRequestCrudController;
use App\Admin\UI\Http\Controller\Hospital\HospitalCrudController;
use App\Admin\UI\Http\Controller\Hospital\HospitalShortNameCrudController;
use App\Admin\UI\Http\Controller\Import\ImportBatchRunCrudController;
use App\Admin\UI\Http\Controller\Import\ImportBatchRunItemCrudController;
use App\Admin\UI\Http\Controller\Import\ImportCrudController;
use App\Admin\UI\Http\Controller\ImportReject\ImportRejectCrudController;
use App\Admin\UI\Http\Controller\IndicationGroup\IndicationGroupCrudController;
use App\Admin\UI\Http\Controller\IndicationNormalized\IndicationNormalizedCrudController;
use App\Admin\UI\Http\Controller\IndicationRaw\IndicationRawCrudController;
use App\Admin\UI\Http\Controller\Infection\InfectionCrudController;
use App\Admin\UI\Http\Controller\JobRun\JobRunCrudController;
use App\Admin\UI\Http\Controller\MciCase\MciCaseCrudController;
use App\Admin\UI\Http\Controller\Media\MediaCrudController;
use App\Admin\UI\Http\Controller\Occasion\OccasionCrudController;
use App\Admin\UI\Http\Controller\Page\HelpArticleCrudController;
use App\Admin\UI\Http\Controller\Page\PageCrudController;
use App\Admin\UI\Http\Controller\Page\PageTranslationCrudController;
use App\Admin\UI\Http\Controller\SecondaryTransport\SecondaryTransportCrudController;
use App\Admin\UI\Http\Controller\Speciality\SpecialityCrudController;
use App\Admin\UI\Http\Controller\State\StateCrudController;
use App\Admin\UI\Http\Controller\Statistics\SavedExplorerViewCrudController;
use App\Admin\UI\Http\Controller\User\UserCrudController;
use App\Admin\UI\Navigation\ContributedAdminMenu;
use App\Allocation\Infrastructure\Repository\HospitalAssignmentRequestRepository;
use App\Analytics\Application\Service\AccessTrendService;
use App\Analytics\Application\Service\AnalyticsDashboardService;
use App\Feedback\Infrastructure\Repository\FeedbackRepository;
use App\Kpi\Application\DTO\KpiChangeDto;
use App\Kpi\Application\Service\KpiDashboardService;
use App\Kpi\Application\Service\KpiPeriod;
use App\Storage\Application\View\StorageReportService;
use App\User\Application\LoginFailure\LoginFailureTrend;
use App\User\Infrastructure\Query\LoginFailureOverviewQuery;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminDashboard;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Asset;
use EasyCorp\Bundle\EasyAdminBundle\Config\Assets;
use EasyCorp\Bundle\EasyAdminBundle\Config\Dashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\MenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Config\UserMenu;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractDashboardController;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGeneratorInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;

#[AdminDashboard(routePath: '/admin', routeName: 'app_admin_dashboard')]
#[IsGranted('ROLE_ADMIN')]
final class DashboardController extends AbstractDashboardController
{
    public function __construct(
        private readonly AdminUrlGeneratorInterface $adminUrlGenerator,
        private readonly FeedbackRepository $feedbackRepository,
        private readonly HospitalAssignmentRequestRepository $assignmentRequestRepository,
        private readonly KpiDashboardService $kpiDashboardService,
        private readonly OperationalDashboardService $operationalDashboardService,
        private readonly MessengerStatsRepository $messengerStatsRepository,
        private readonly AnalyticsDashboardService $analyticsDashboardService,
        private readonly StorageReportService $storageReportService,
        private readonly MessengerMonitoringService $messengerMonitoringService,
        private readonly AccessTrendService $accessTrendService,
        private readonly RequestStack $requestStack,
        private readonly LoginFailureOverviewQuery $loginFailureOverview,
        private readonly ClockInterface $clock,
        private readonly ContributedAdminMenu $contributedMenu,
    ) {
    }

    #[\Override]
    public function index(): Response
    {
        $health = $this->operationalDashboardService->getHealthStatus();
        $period = KpiPeriod::fromQuery($this->requestStack->getCurrentRequest()?->query->getString('period') ?? '');
        $activeUsers = $this->analyticsDashboardService->getActiveUsers();

        return $this->render('@Admin/dashboard/index.html.twig', [
            'kpi_users' => $activeUsers,
            'kpi_users_change' => new KpiChangeDto(
                null === $activeUsers['previousMau'] ? null : KpiDashboardService::percentChange($activeUsers['mau'], $activeUsers['previousMau']),
                KpiChangeDto::UNIT_PERCENT,
            ),
            'kpi_usage_trend' => $this->analyticsDashboardService->getUsageTrend($period->days(), $period->bucket()),
            'kpi_users_url' => $this->adminUrlGenerator->setRoute('app_admin_dashboard_operations_usage_analytics_overview')->generateUrl(),
            'kpi_period' => $period,
            'kpi_periods' => KpiPeriod::cases(),
            'kpi_cards' => $this->kpiDashboardService->getCards($period),
            'kpi_chart' => $this->kpiDashboardService->getChart($period),
            // The import quality page has no "all" period; all data opens its longest period.
            'kpi_chart_url' => $this->adminUrlGenerator->setRoute('app_admin_dashboard_operations_import_quality_index', ['period' => $period->days() ?? KpiPeriod::Days365->days()])->generateUrl(),
            'ops_messenger' => $this->operationalDashboardService->getMessengerStatus($health),
            'ops_storage' => $this->operationalDashboardService->getStorageSummary(),
            'ops_storage_url' => $this->adminUrlGenerator->setRoute('app_admin_dashboard_operations_storage')->generateUrl(),
            'ops_sign_in' => $this->signInTrend($period),
            'ops_sign_in_url' => $this->adminUrlGenerator->setRoute('app_admin_dashboard_operations_sign_in_security_index')->generateUrl(),
            'ops_health' => $health,
            'recent_notifications' => $this->operationalDashboardService->getRecentNotificationEvents(),
        ]);
    }

    #[\Override]
    public function configureAssets(): Assets
    {
        return Assets::new()
            ->addAssetMapperEntry(Asset::new('admin-kpi'));
    }

    #[AdminRoute(path: '/operations/failed-messages', name: 'operations_failed_messages')]
    public function failedMessagesIndex(): Response
    {
        return $this->render('@Admin/operations/failed_messages_index.html.twig', [
            'messages' => $this->messengerStatsRepository->findFailedMessages(),
            'total_count' => $this->messengerStatsRepository->countFailedMessages(),
        ]);
    }

    #[AdminRoute(path: '/operations/messenger', name: 'operations_messenger')]
    public function messenger(Request $request): Response
    {
        return $this->render('@Admin/operations/messenger/index.html.twig', [
            'report' => $this->messengerMonitoringService->report(MessengerMonitoringPeriod::fromQuery($request->query->getString('period'))),
            'periods' => MessengerMonitoringPeriod::cases(),
        ]);
    }

    #[AdminRoute(path: '/operations/storage', name: 'operations_storage')]
    public function storage(): Response
    {
        return $this->render('@Admin/operations/storage/index.html.twig', [
            'disk_usage' => $this->storageReportService->diskUsage(),
            'imports_url' => $this->adminUrlGenerator->setController(ImportCrudController::class)->generateUrl(),
            'media_url' => $this->adminUrlGenerator->setController(MediaCrudController::class)->generateUrl(),
        ]);
    }

    #[AdminRoute(path: '/operations/usage-analytics', name: 'operations_usage_analytics')]
    public function usageAnalytics(): RedirectResponse
    {
        return $this->redirectToRoute('app_admin_dashboard_operations_usage_analytics_overview');
    }

    #[AdminRoute(path: '/operations/usage-analytics/overview', name: 'operations_usage_analytics_overview')]
    public function usageAnalyticsOverview(): Response
    {
        return $this->render('@Admin/operations/usage_analytics/overview.html.twig', [
            'overview' => $this->analyticsDashboardService->getOverview(),
        ]);
    }

    #[AdminRoute(path: '/operations/usage-analytics/accesses', name: 'operations_usage_analytics_accesses')]
    public function usageAnalyticsAccesses(): Response
    {
        return $this->render('@Admin/operations/usage_analytics/accesses.html.twig', [
            'trend' => $this->accessTrendService->getTrend(),
        ]);
    }

    #[AdminRoute(path: '/operations/failed-messages/delete-selected', name: 'operations_failed_messages_delete_selected', options: ['methods' => ['POST']])]
    public function deleteSelectedFailedMessages(Request $request): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('failed_messages_delete_batch', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        /** @var list<int|string> $rawIds */
        $rawIds = $request->request->all('ids');
        $ids = array_values(array_filter(array_map(
            static fn (mixed $value): ?int => is_numeric($value) ? (int) $value : null,
            $rawIds,
        )));

        if ([] === $ids) {
            $this->addFlash('warning', new TranslatableMessage('ops.failed_messages.flash.none_selected', domain: 'admin'));

            return $this->redirectToFailedMessagesIndex();
        }

        $deleted = $this->messengerStatsRepository->deleteFailedMessagesByIds($ids);
        $this->addFlash('success', new TranslatableMessage('ops.failed_messages.flash.deleted_many', ['%count%' => $deleted], 'admin'));

        return $this->redirectToFailedMessagesIndex();
    }

    #[AdminRoute(path: '/operations/failed-messages/delete-all', name: 'operations_failed_messages_delete_all', options: ['methods' => ['POST']])]
    public function deleteAllFailedMessages(Request $request): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('failed_messages_delete_all', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $deleted = $this->messengerStatsRepository->deleteAllFailedMessages();
        $this->addFlash('success', new TranslatableMessage('ops.failed_messages.flash.deleted_all', ['%count%' => $deleted], 'admin'));

        return $this->redirectToFailedMessagesIndex();
    }

    #[AdminRoute(path: '/operations/failed-messages/{id}', name: 'operations_failed_messages_detail', options: ['requirements' => ['id' => '\d+']])]
    public function failedMessagesDetail(int $id): Response
    {
        $message = $this->messengerStatsRepository->findFailedMessageById($id);
        if (null === $message) {
            throw new NotFoundHttpException('Failed message not found.');
        }

        return $this->render('@Admin/operations/failed_messages_detail.html.twig', [
            'message' => $message,
            'back_url' => $this->adminUrlGenerator
                ->setRoute('app_admin_dashboard_operations_failed_messages')
                ->generateUrl(),
            'delete_url' => $this->adminUrlGenerator
                ->setRoute('app_admin_dashboard_operations_failed_messages_delete', ['id' => $id])
                ->generateUrl(),
        ]);
    }

    #[AdminRoute(path: '/operations/failed-messages/{id}/delete', name: 'operations_failed_messages_delete', options: ['methods' => ['POST'], 'requirements' => ['id' => '\d+']])]
    public function deleteFailedMessage(int $id, Request $request): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('failed_message_delete_'.$id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        if (!$this->messengerStatsRepository->deleteFailedMessageById($id)) {
            throw new NotFoundHttpException('Failed message not found.');
        }

        $this->addFlash('success', new TranslatableMessage('ops.failed_messages.flash.deleted_one', domain: 'admin'));

        return $this->redirectToFailedMessagesIndex();
    }

    private function routeExists(string $route): bool
    {
        try {
            $this->generateUrl($route);

            return true;
        } catch (RouteNotFoundException) {
            return false;
        }
    }

    /**
     * The finished days of the period, grouped like the other dashboard charts; all data starts with the first daily row
     * (kept for one year).
     */
    private function signInTrend(KpiPeriod $period): LoginFailureTrend
    {
        $now = $this->clock->now();
        $today = $now->setTime(0, 0);
        $days = $period->days();
        $from = null === $days ? ($this->loginFailureOverview->firstDailyDate() ?? $today) : $today->modify(\sprintf('-%d days', $days));

        return LoginFailureTrend::build(
            $this->loginFailureOverview->dailySince($from),
            \count($this->loginFailureOverview->lockedAccounts($now)),
            $from,
            $today,
            $period->bucket(),
        );
    }

    private function redirectToFailedMessagesIndex(): RedirectResponse
    {
        return $this->redirect(
            $this->adminUrlGenerator
                ->setRoute('app_admin_dashboard_operations_failed_messages')
                ->generateUrl(),
        );
    }

    #[\Override]
    public function configureDashboard(): Dashboard
    {
        return Dashboard::new()
            ->setTitle('Admin');
    }

    #[\Override]
    public function configureUserMenu(UserInterface $user): UserMenu
    {
        // EasyAdmin links the logout with a GET request, but the logout accepts only POST (#2461);
        // administrators sign out from the application's user menu.
        return parent::configureUserMenu($user)->disableLogoutLink();
    }

    #[\Override]
    public function configureMenuItems(): iterable
    {
        yield MenuItem::linkToDashboard(new TranslatableMessage('menu.dashboard', domain: 'admin'), 'fas fa-house');
        yield MenuItem::linkToRoute(new TranslatableMessage('menu.back_to_frontend', domain: 'admin'), 'fas fa-backward-fast', 'app_default');
        yield MenuItem::section(new TranslatableMessage('menu.section.management', domain: 'admin'));
        // Pending hospital assignment requests (#975) show their count on the entry and, collapsed, on the group.
        $pendingAssignmentRequests = $this->assignmentRequestRepository->countPending();
        $assignmentRequestMenu = MenuItem::linkTo(HospitalAssignmentRequestCrudController::class, new TranslatableMessage('menu.users.assignment_requests', domain: 'admin'), 'fas fa-user-plus');
        $usersMenu = MenuItem::subMenu(new TranslatableMessage('menu.users', domain: 'admin'), 'fas fa-users')
            ->setCssClass('ea-sidebar-link-summary-badge');
        if ($pendingAssignmentRequests > 0) {
            $assignmentRequestMenu->setBadge($pendingAssignmentRequests, 'warning');
            $usersMenu->setBadge($pendingAssignmentRequests, 'warning');
        }

        yield $usersMenu->setSubItems([
            MenuItem::linkTo(UserCrudController::class, new TranslatableMessage('menu.users.accounts', domain: 'admin'), 'fas fa-user'),
            $assignmentRequestMenu,
            MenuItem::linkTo(HospitalAccessGrantCrudController::class, new TranslatableMessage('menu.users.hospital_access', domain: 'admin'), 'fas fa-key'),
            // Onboarding overview (#2476): participant onboarding and the "What's new for you" card per release.
            MenuItem::linkToRoute(new TranslatableMessage('menu.users.onboarding', domain: 'admin'), 'fas fa-shoe-prints', 'app_admin_dashboard_users_onboarding_index'),
        ]);

        $openFeedbackCount = $this->feedbackRepository->countOpen();
        $quarantinedFeedbackCount = $this->feedbackRepository->countQuarantined();
        // Collapsed, the group badge shows the open normal feedback; expanded, it is hidden by CSS
        // (ea-sidebar-link-summary-badge) and each entry shows its own count. The quarantine count
        // has another colour; quarantined content is shown only after the reviewer opens it.
        $inboxMenu = MenuItem::linkTo(FeedbackCrudController::class, new TranslatableMessage('menu.feedback.inbox', domain: 'admin'), 'fas fa-inbox');
        $quarantineMenu = MenuItem::linkTo(FeedbackQuarantineCrudController::class, new TranslatableMessage('menu.feedback.quarantine', domain: 'admin'), 'fas fa-shield-halved');
        $feedbackMenu = MenuItem::subMenu(new TranslatableMessage('menu.feedback', domain: 'admin'), 'fas fa-comment-dots')
            ->setCssClass('ea-sidebar-link-summary-badge');
        if ($openFeedbackCount > 0) {
            $inboxMenu->setBadge($openFeedbackCount, 'info');
            $feedbackMenu->setBadge($openFeedbackCount, 'info');
        }

        if ($quarantinedFeedbackCount > 0) {
            $quarantineMenu->setBadge($quarantinedFeedbackCount, 'warning');
        }

        $feedbackMenu->setSubItems([$inboxMenu, $quarantineMenu]);

        yield $feedbackMenu;

        yield MenuItem::section(new TranslatableMessage('menu.section.data', domain: 'admin'));
        // Order and icons follow the Explore catalog of the application (cases, organisation, structure,
        // features); the Font Awesome icons match its Tabler icons.
        yield MenuItem::subMenu(new TranslatableMessage('menu.data', domain: 'admin'), 'fas fa-table-list')->setSubItems([
            MenuItem::linkTo(AllocationCrudController::class, new TranslatableMessage('menu.data.allocations', domain: 'admin'), 'fas fa-truck-medical'),
            MenuItem::linkTo(MciCaseCrudController::class, new TranslatableMessage('menu.data.mci_cases', domain: 'admin'), 'fas fa-triangle-exclamation'),
            MenuItem::linkTo(HospitalCrudController::class, new TranslatableMessage('menu.data.hospitals', domain: 'admin'), 'fas fa-hospital'),
            MenuItem::linkTo(HospitalShortNameCrudController::class, new TranslatableMessage('menu.data.hospital_short_names', domain: 'admin'), 'fas fa-tag'),
            MenuItem::linkTo(StateCrudController::class, new TranslatableMessage('menu.data.states', domain: 'admin'), 'fas fa-map'),
            MenuItem::linkTo(DispatchAreaCrudController::class, new TranslatableMessage('menu.data.dispatch_areas', domain: 'admin'), 'fas fa-location-dot'),
            MenuItem::linkTo(DistrictCrudController::class, new TranslatableMessage('menu.data.districts', domain: 'admin'), 'fas fa-map-location-dot'),
            MenuItem::linkTo(SpecialityCrudController::class, new TranslatableMessage('menu.data.specialities', domain: 'admin'), 'fas fa-sitemap'),
            MenuItem::linkTo(DepartmentCrudController::class, new TranslatableMessage('menu.data.departments', domain: 'admin'), 'fas fa-bed'),
            MenuItem::linkTo(IndicationNormalizedCrudController::class, new TranslatableMessage('menu.data.indications_normalized', domain: 'admin'), 'fas fa-heart-pulse'),
            MenuItem::linkTo(IndicationRawCrudController::class, new TranslatableMessage('menu.data.indications_raw', domain: 'admin'), 'fas fa-file-lines'),
            MenuItem::linkTo(IndicationGroupCrudController::class, new TranslatableMessage('menu.data.indication_groups', domain: 'admin'), 'fas fa-layer-group'),
            MenuItem::linkTo(AssignmentCrudController::class, new TranslatableMessage('menu.data.assignments', domain: 'admin'), 'fas fa-right-left'),
            MenuItem::linkTo(InfectionCrudController::class, new TranslatableMessage('menu.data.infections', domain: 'admin'), 'fas fa-virus'),
            MenuItem::linkTo(OccasionCrudController::class, new TranslatableMessage('menu.data.occasions', domain: 'admin'), 'fas fa-flag'),
            MenuItem::linkTo(SecondaryTransportCrudController::class, new TranslatableMessage('menu.data.secondary_transports', domain: 'admin'), 'fas fa-helicopter'),
            // Links other contexts and plugins add to this submenu (Menu::ADMIN_GROUP_DATA, #2698).
            ...$this->contributedMenu->dataItems(),
        ]);
        // The ED visit plugin owns these pages; they are linked by route name because no context may use Encounter
        // (deptrac), and only while the plugin is installed (#1300).
        $mtsCatalogItems = array_values(array_filter([
            'app_admin_dashboard_encounter_mts_diagram_index' => MenuItem::linkToRoute(new TranslatableMessage('menu.data.mts_catalog.diagrams', domain: 'admin'), 'fas fa-diagram-project', 'app_admin_dashboard_encounter_mts_diagram_index'),
            'app_admin_dashboard_encounter_mts_indicator_index' => MenuItem::linkToRoute(new TranslatableMessage('menu.data.mts_catalog.indicators', domain: 'admin'), 'fas fa-list', 'app_admin_dashboard_encounter_mts_indicator_index'),
            'app_admin_dashboard_encounter_mts_alias_index' => MenuItem::linkToRoute(new TranslatableMessage('menu.data.mts_catalog.aliases', domain: 'admin'), 'fas fa-clone', 'app_admin_dashboard_encounter_mts_alias_index'),
            'app_admin_dashboard_encounter_mts_assignment_index' => MenuItem::linkToRoute(new TranslatableMessage('menu.data.mts_catalog.assignments', domain: 'admin'), 'fas fa-link', 'app_admin_dashboard_encounter_mts_assignment_index'),
            // Pilot page for administrators and catalog reviewers (ADR 033), outside the back office.
            'app_tools_encounter_plausibility' => MenuItem::linkToRoute(new TranslatableMessage('menu.data.mts_catalog.plausibility', domain: 'admin'), 'fas fa-table-cells', 'app_tools_encounter_plausibility'),
        ], $this->routeExists(...), \ARRAY_FILTER_USE_KEY));
        if ([] !== $mtsCatalogItems) {
            yield MenuItem::subMenu(new TranslatableMessage('menu.data.mts_catalog', domain: 'admin'), 'fas fa-stethoscope')->setSubItems($mtsCatalogItems);
        }

        yield MenuItem::subMenu(new TranslatableMessage('menu.imports', domain: 'admin'), 'fas fa-file-import')->setSubItems([
            MenuItem::linkTo(ImportCrudController::class, new TranslatableMessage('menu.imports.imports', domain: 'admin'), 'fas fa-database'),
            MenuItem::linkToRoute(new TranslatableMessage('import_quality.menu', domain: 'admin'), 'fas fa-file-circle-exclamation', 'app_admin_dashboard_operations_import_quality_index'),
            MenuItem::linkTo(ImportRejectCrudController::class, new TranslatableMessage('menu.imports.rejects', domain: 'admin'), 'fas fa-ban'),
            // EasyAdmin renders two menu levels only, so the batch pages sit directly in this submenu.
            MenuItem::linkTo(ImportBatchRunCrudController::class, new TranslatableMessage('menu.imports.batch_runs', domain: 'admin'), 'fas fa-boxes-stacked'),
            MenuItem::linkTo(ImportBatchRunItemCrudController::class, new TranslatableMessage('menu.imports.batch_items', domain: 'admin'), 'fas fa-list-check'),
        ]);
        yield MenuItem::linkTo(SavedExplorerViewCrudController::class, new TranslatableMessage('menu.explorer_views', domain: 'admin'), 'fas fa-chart-bar');

        // Encounter data (#2698): the encounter list of Encounter and the groups of encounter schema plugins, from the
        // navigation tree (Menu::ADMIN_GROUP_ENCOUNTER_DATA); left out while it has no visible entry.
        yield from $this->contributedMenu->encounterDataSection();

        yield MenuItem::section(new TranslatableMessage('menu.section.content', domain: 'admin'));
        yield MenuItem::subMenu(new TranslatableMessage('menu.blog', domain: 'admin'), 'fas fa-book')->setSubItems([
            MenuItem::linkTo(PostCrudController::class, new TranslatableMessage('menu.blog.posts', domain: 'shared'), 'fas fa-align-left'),
            MenuItem::linkTo(PostCategoryCrudController::class, new TranslatableMessage('menu.blog.categories', domain: 'shared'), 'fas fa-folder'),
            MenuItem::linkTo(PostCommentCrudController::class, new TranslatableMessage('menu.blog.comments', domain: 'shared'), 'fas fa-comments'),
            MenuItem::linkTo(PostTagCrudController::class, new TranslatableMessage('menu.blog.tags', domain: 'shared'), 'fas fa-tags'),
        ]);
        yield MenuItem::subMenu(new TranslatableMessage('menu.pages', domain: 'admin'), 'fas fa-file-lines')->setSubItems([
            MenuItem::linkTo(PageCrudController::class, new TranslatableMessage('label.pages', domain: 'content'), 'fas fa-file'),
            MenuItem::linkTo(PageTranslationCrudController::class, new TranslatableMessage('label.page_translations', domain: 'content'), 'fas fa-language'),
            MenuItem::linkTo(HelpArticleCrudController::class, new TranslatableMessage('label.help_articles', domain: 'content'), 'fas fa-circle-question'),
        ]);
        yield MenuItem::linkTo(MediaCrudController::class, new TranslatableMessage('label.media_library', domain: 'content'), 'fas fa-photo-film');

        yield MenuItem::section(new TranslatableMessage('usage_analytics.menu.section', domain: 'admin'));
        yield MenuItem::linkToRoute(new TranslatableMessage('usage_analytics.menu.overview', domain: 'admin'), 'fas fa-gauge-high', 'app_admin_dashboard_operations_usage_analytics_overview');
        yield MenuItem::linkToRoute(new TranslatableMessage('usage_analytics.menu.accesses', domain: 'admin'), 'fas fa-chart-column', 'app_admin_dashboard_operations_usage_analytics_accesses');

        yield MenuItem::section(new TranslatableMessage('menu.section.system', domain: 'admin'));
        // The audit timeline is the only log page, so it stays a direct entry instead of a submenu of one.
        yield MenuItem::linkToRoute(new TranslatableMessage('audit.timeline.title', domain: 'admin'), 'fas fa-clipboard-list', 'app_admin_dashboard_audit_timeline');
        yield MenuItem::subMenu(new TranslatableMessage('menu.system.monitoring', domain: 'admin'), 'fas fa-wave-square')->setSubItems([
            MenuItem::linkToRoute(new TranslatableMessage('ops.messenger.menu', domain: 'admin'), 'fas fa-tower-broadcast', 'app_admin_dashboard_operations_messenger'),
            MenuItem::linkToRoute(new TranslatableMessage('menu.system.failed_messages', domain: 'admin'), 'fas fa-circle-exclamation', 'app_admin_dashboard_operations_failed_messages'),
            MenuItem::linkTo(JobRunCrudController::class, new TranslatableMessage('admin.job_run.menu', domain: 'admin'), 'fas fa-stopwatch'),
            MenuItem::linkToRoute(new TranslatableMessage('storage.menu.disk_usage', domain: 'storage'), 'fas fa-hard-drive', 'app_admin_dashboard_operations_storage'),
            MenuItem::linkToRoute(new TranslatableMessage('sign_in_security.menu', domain: 'admin'), 'fas fa-user-lock', 'app_admin_dashboard_operations_sign_in_security_index'),
            MenuItem::linkTo(MonthlyReminderDispatchCrudController::class, new TranslatableMessage('menu.system.monthly_reminders', domain: 'admin'), 'fas fa-envelope'),
        ]);
        yield MenuItem::subMenu(new TranslatableMessage('menu.system.configuration', domain: 'admin'), 'fas fa-sliders')->setSubItems([
            MenuItem::linkToRoute(new TranslatableMessage('navigation.inspector.menu_label', domain: 'admin'), 'fas fa-compass', 'app_admin_dashboard_operations_navigation_index'),
            MenuItem::linkTo(CookieConsentCrudController::class, new TranslatableMessage('menu.system.cookie_consents', domain: 'admin'), 'fas fa-cookie-bite'),
        ]);
        yield MenuItem::linkToRoute(new TranslatableMessage('diagnostics.menu', domain: 'admin'), 'fas fa-stethoscope', 'app_admin_dashboard_operations_system_diagnostics_index');
    }
}
