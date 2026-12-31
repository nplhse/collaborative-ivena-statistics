<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\Volume;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Domain\HospitalPermissionMask;
use App\Allocation\Infrastructure\Repository\HospitalAccessGrantRepository;
use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\Shared\Application\DateTime\DurationClockInterface;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\StatisticsFilterFactory;
use App\Statistics\ClosureAnalytics\Application\ClosureAnalyticsCriteriaFactory;
use App\Statistics\ClosureAnalytics\Application\ClosureOverviewCache;
use App\Statistics\ClosureAnalytics\Infrastructure\Projection\ClosureAnalysisRebuilder;
use App\Statistics\ClosureAnalytics\Infrastructure\Projection\ClosureRebuildScheduler;
use App\Statistics\ClosureAnalytics\UI\Http\Controller\ClosureAnalyticsFilterRequestResolver;
use App\Statistics\ClosureAnalytics\UI\Http\Controller\ClosureAnalyticsScopeRedirector;
use App\Statistics\UI\Http\Controller\StatisticsFilterInputFactory;
use App\User\Domain\Entity\User;
use App\User\Infrastructure\Repository\UserRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Fills the closure volume burden cache after a rebuild cleared it (#1012), so the first visitor of the overview does
 * not pay for the calculation (3 s for one hospital, 15–17 s for 30 hospitals before #1013). The overview analysis and
 * the duration metrics of the same criteria are warmed too, since they share the pool (#2589).
 *
 * Warmed are the overview criteria of the users who may see the touched hospitals (owner and grants with the
 * Statistics permission): the default overview, "my hospitals" and each touched hospital alone, without closure
 * filters and in the default period. The default overview of the administrators (all hospitals) comes last (#3517).
 * Other filter combinations stay lazy. The criteria are built like the volume
 * burden frame builds them (scope redirect, statistics filter, closure filter, criteria factory), otherwise the keys
 * (a hash of the serialized criteria) would never be hit. Criteria do not contain the user, so two users with the
 * same scope share one entry.
 *
 * The run stops early when a closure rebuild is pending, because that rebuild clears the cache again, and after
 * {@see self::MAX_COMBINATIONS} distinct criteria (the rest is skipped and counted in the log).
 */
final readonly class ClosureVolumeBurdenWarmer
{
    public const int MAX_COMBINATIONS = 100;

    /** A redirect target is canonical; more than this many steps would mean a loop. */
    private const int MAX_REDIRECT_STEPS = 3;

    public function __construct(
        private HospitalRepository $hospitals,
        private HospitalAccessGrantRepository $grants,
        private UserRepository $userRepository,
        private HospitalAccessInterface $hospitalAccess,
        private ClosureAnalysisRebuilder $analysis,
        private ClosureRebuildScheduler $scheduler,
        private ClosureAnalyticsScopeRedirector $scopeRedirector,
        private StatisticsFilterInputFactory $filterInputFactory,
        private StatisticsFilterFactory $filterFactory,
        private ClosureAnalyticsCriteriaFactory $criteriaFactory,
        private ClosureVolumeBurdenCache $burdenCache,
        private ClosureOverviewCache $overviewCache,
        private DurationClockInterface $durationClock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<int>|null $hospitalIds null for every hospital with closure data
     * @param positive-int   $limit       at most this many distinct criteria per run
     *
     * @return int the number of distinct criteria warmed
     */
    public function warm(?array $hospitalIds = null, int $limit = self::MAX_COMBINATIONS): int
    {
        $started = $this->durationClock->start();
        $hospitalIds = array_values(array_unique($hospitalIds ?? $this->analysis->hospitalIds()));
        $queries = $this->queriesPerUser($hospitalIds);

        $warmed = [];
        $skipped = 0;
        $stopped = false;
        foreach ($queries as [$user, $query]) {
            if (\count($warmed) >= $limit) {
                ++$skipped;
                continue;
            }
            if ($this->scheduler->hasPending()) {
                $stopped = true;
                break;
            }

            // The frame request of the page: its query, read by the same resolvers as the controller.
            $request = new Request($query);
            $criteria = $this->criteriaFactory->create(
                $user,
                $this->filterFactory->createFromInput($this->filterInputFactory->fromQuery($request->query, $user), $user),
                ClosureAnalyticsFilterRequestResolver::fromRequest($request),
            );
            $key = hash('xxh128', serialize($criteria));
            if (isset($warmed[$key])) {
                continue;
            }
            $warmed[$key] = true;
            $this->burdenCache->burden($criteria, ClosureVolumeStratum::All);
            $this->overviewCache->metrics($criteria);
            $this->overviewCache->overview($criteria);
            $this->overviewCache->timeSeries($criteria);
        }

        $this->logger->info('closure_volume_burden.warmed', [
            'hospitals' => \count($hospitalIds),
            'requests' => \count($queries),
            'warmed' => \count($warmed),
            'skipped_over_limit' => $skipped,
            'stopped_for_pending_rebuild' => $stopped,
            'duration_ms' => $this->durationClock->elapsedMilliseconds($started),
            'memory_peak_mb' => round(memory_get_peak_usage(true) / 1_048_576, 1),
        ]);

        return \count($warmed);
    }

    /**
     * The canonical overview queries of every user who may see one of the hospitals, and of one administrator: all
     * administrators share the same criteria.
     *
     * @param list<int> $hospitalIds
     *
     * @return list<array{User, array<string, mixed>}>
     */
    private function queriesPerUser(array $hospitalIds): array
    {
        /** @var array<int, User> $users */
        $users = [];
        /** @var array<int, list<int>> $hospitalsOfUser user id => the touched hospitals the user may see */
        $hospitalsOfUser = [];
        foreach ($hospitalIds as $hospitalId) {
            $hospital = $this->hospitals->findById($hospitalId);
            if (!$hospital instanceof Hospital) {
                continue;
            }
            foreach ($this->statisticsUsers($hospital) as $user) {
                $userId = (int) $user->getId();
                // Same permission check as the hospital scope of the page.
                if (!$this->hospitalAccess->canSelectHospitalScope($user, $hospitalId)) {
                    continue;
                }
                $users[$userId] = $user;
                $hospitalsOfUser[$userId][] = $hospitalId;
            }
        }

        $queries = [];
        foreach ($users as $userId => $user) {
            $userHospitalIds = $hospitalsOfUser[$userId] ?? [];
            $queries[] = [$user, $this->canonicalQuery([], $user)];
            $queries[] = [$user, $this->canonicalQuery(['scope' => StatisticsFilterScope::MyHospitals->value], $user)];
            foreach ($userHospitalIds as $hospitalId) {
                $queries[] = [$user, $this->canonicalQuery(['scope' => StatisticsFilterScope::Hospital->value, 'hospital' => (string) $hospitalId], $user)];
            }
        }

        $administrator = [] === $hospitalIds ? null : $this->userRepository->findFirstActiveAdministrator();
        if ($administrator instanceof User) {
            $queries[] = [$administrator, $this->canonicalQuery([], $administrator)];
        }

        return $queries;
    }

    /**
     * @return list<User> the owner and the users with a grant that includes the Statistics permission
     */
    private function statisticsUsers(Hospital $hospital): array
    {
        $users = [];
        $owner = $hospital->getOwner();
        if ($owner instanceof User && null !== $owner->getId()) {
            $users[] = $owner;
        }
        foreach ($this->grants->findForHospital($hospital) as $grant) {
            $user = $grant->getUser();
            if ($user instanceof User && null !== $user->getId() && HospitalPermissionMask::has($grant->getPermissions(), HospitalPermission::Statistics)) {
                $users[] = $user;
            }
        }

        return $users;
    }

    /**
     * The query the page ends up with after its scope redirect; the volume burden frame gets the same query.
     *
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private function canonicalQuery(array $query, User $user): array
    {
        for ($step = 0; $step < self::MAX_REDIRECT_STEPS; ++$step) {
            $next = $this->scopeRedirector->canonicalRedirectQuery($query, $user);
            if (null === $next) {
                break;
            }
            $query = $next;
        }

        return $query;
    }
}
