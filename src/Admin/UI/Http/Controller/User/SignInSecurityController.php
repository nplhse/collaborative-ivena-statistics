<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\User;

use App\Kpi\Application\Service\KpiPeriod;
use App\User\Application\LoginFailure\LoginFailureIncident;
use App\User\Application\LoginFailure\LoginFailureTrend;
use App\User\Domain\Entity\LoginFailureDaily;
use App\User\Domain\Entity\User;
use App\User\Infrastructure\Query\LoginFailureDayQuery;
use App\User\Infrastructure\Query\LoginFailureIncidentQuery;
use App\User\Infrastructure\Query\LoginFailureOverviewQuery;
use App\User\Infrastructure\Security\AccountLock\AccountLock;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGeneratorInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Failed sign-ins (#1487): today's counts, the accounts locked right now (#1762) with "Lift lock", the finished days of
 * a period, and the incidents of the days for which single failures are kept, with the affected accounts (#2861).
 */
#[IsGranted('ROLE_ADMIN')]
#[AdminRoute(path: '/operations/sign-in-security', name: 'operations_sign_in_security')]
final class SignInSecurityController extends AbstractController
{
    /** Daily rows are kept for one year, so "all data" would show the same as 365 days. */
    private const array PERIODS = [KpiPeriod::Days30, KpiPeriod::Days90, KpiPeriod::Days365];

    private const int PAGE_SIZE = 20;

    private const int MAX_IPS = 20;

    public function __construct(
        private readonly LoginFailureOverviewQuery $overview,
        private readonly LoginFailureIncidentQuery $incidentQuery,
        private readonly LoginFailureDayQuery $dayQuery,
        private readonly AccountLock $accountLock,
        private readonly EntityManagerInterface $entityManager,
        private readonly AdminUrlGeneratorInterface $adminUrlGenerator,
        private readonly ClockInterface $clock,
        #[Autowire(param: 'app.security.account_lock.enabled')]
        private readonly bool $lockEnabled,
    ) {
    }

    #[AdminRoute(path: '/', name: 'index', options: ['methods' => ['GET']])]
    public function index(Request $request): Response
    {
        $now = $this->clock->now();
        $today = $now->setTime(0, 0);
        $period = KpiPeriod::fromQuery($request->query->getString('period'));
        $period = \in_array($period, self::PERIODS, true) ? $period : KpiPeriod::Days30;
        $from = $today->modify(\sprintf('-%d days', (int) $period->days()));
        $daily = $this->overview->dailySince($from);
        $lockedAccounts = $this->overview->lockedAccounts($now);

        $incidents = $this->incidentQuery->since($this->oldestKept());
        $listed = array_values(array_filter($incidents, static fn (LoginFailureIncident $incident): bool => $incident->isListed()));
        $lastPage = max(1, (int) ceil(\count($listed) / self::PAGE_SIZE));
        $page = min(max(1, $request->query->getInt('page', 1)), $lastPage);

        return $this->render('@Admin/operations/sign_in_security/index.html.twig', [
            'lock_enabled' => $this->lockEnabled,
            'today' => $this->dayQuery->countDay($today, $today->modify('+1 day')),
            'locked_accounts' => $lockedAccounts,
            'period' => $period,
            'periods' => self::PERIODS,
            'daily' => $daily,
            'trend' => LoginFailureTrend::build($daily, \count($lockedAccounts), $from, $today, $period->bucket()),
            'incidents' => \array_slice($listed, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE),
            'incident_count' => \count($listed),
            'small_incident_count' => \count($incidents) - \count($listed),
            'page' => $page,
            'page_size' => self::PAGE_SIZE,
        ]);
    }

    #[AdminRoute(path: '/incidents/{id}', name: 'incident', options: ['methods' => ['GET'], 'requirements' => ['id' => '\d+']])]
    public function incident(int $id): Response
    {
        $incident = array_find(
            $this->incidentQuery->since($this->oldestKept()),
            static fn (LoginFailureIncident $incident): bool => $incident->id === $id && $incident->isListed(),
        );
        if (!$incident instanceof LoginFailureIncident) {
            throw new NotFoundHttpException('Incident not found.');
        }

        return $this->render('@Admin/operations/sign_in_security/incident.html.twig', [
            'incident' => $incident,
            'affected' => $this->incidentQuery->affectedAccounts($incident),
            'ips' => $this->incidentQuery->topIps($incident, self::MAX_IPS),
        ]);
    }

    #[AdminRoute(path: '/{id}/unlock', name: 'unlock', options: ['methods' => ['POST'], 'requirements' => ['id' => '\d+']])]
    public function unlock(int $id, Request $request): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('sign_in_unlock_'.$id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $user = $this->entityManager->find(User::class, $id);
        if (!$user instanceof User) {
            throw new NotFoundHttpException('User not found.');
        }

        $this->accountLock->unlock($user);
        $this->addFlash('success', new TranslatableMessage('sign_in_security.flash.unlocked', ['username' => $user->getUserIdentifier()], 'admin'));

        return $this->redirect($this->adminUrlGenerator->setRoute('app_admin_dashboard_operations_sign_in_security_index')->generateUrl());
    }

    /** Start of the oldest day whose single failures are complete; the daily job deletes older ones. */
    private function oldestKept(): \DateTimeImmutable
    {
        return $this->clock->now()->setTime(0, 0)->modify(\sprintf('-%d days', LoginFailureDaily::EVENT_RETENTION_DAYS));
    }
}
