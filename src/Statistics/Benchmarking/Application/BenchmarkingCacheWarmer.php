<?php

declare(strict_types=1);

namespace App\Statistics\Benchmarking\Application;

use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Domain\HospitalPermissionMask;
use App\Allocation\Infrastructure\Repository\HospitalAccessGrantRepository;
use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\Shared\Application\DateTime\DurationClockInterface;
use App\Shared\Infrastructure\Doctrine\TableWriteVersion;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\StatisticsFilterFactory;
use App\Statistics\UI\Http\Controller\StatisticsFilterInputFactory;
use App\Statistics\UI\Http\Controller\StatisticsPublicScopeRedirector;
use App\User\Domain\Entity\User;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Fills the benchmarking report cache after the projection changed (#2327), so the first visitor of
 * `/statistics/benchmarking` does not pay for the comparison over the whole projection (about 4 s on 2.1 M rows).
 *
 * Warmed is the default view, the page the menu opens: "my hospitals, last 12 months" against "hospital cohort,
 * all time" for every user who may use the benchmarking scope (owners and grants with the Benchmarking permission),
 * and the public default for everybody else. The reports are built by {@see BenchmarkPageReportBuilder} from the same
 * query the page ends up with after its redirects, so the cache keys match. Users with the same hospitals and the same
 * small-cell rule share one entry; for them the run only finds the entry of the first. Other selections stay lazy.
 *
 * The run stops when the projection changes again, because that change makes new keys and queues the next run, and
 * after {@see self::MAX_USERS} users.
 */
final readonly class BenchmarkingCacheWarmer
{
    public const int MAX_USERS = 100;

    private const int MAX_REDIRECT_STEPS = 3;

    public function __construct(
        private HospitalRepository $hospitals,
        private HospitalAccessGrantRepository $grants,
        private HospitalAccessInterface $hospitalAccess,
        private BenchmarkDefaultResolver $defaultResolver,
        private StatisticsPublicScopeRedirector $publicScopeRedirector,
        private StatisticsFilterInputFactory $filterInputFactory,
        private StatisticsFilterFactory $filterFactory,
        private BenchmarkPageReportBuilder $reportBuilder,
        private TableWriteVersion $tableWriteVersion,
        private DurationClockInterface $durationClock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param positive-int $limit   at most this many users per run (the public default counts as one)
     * @param string|null  $version the projection write version to warm for; null for the current one. A run stops as
     *                              soon as the projection is at another version.
     *
     * @return int the number of reports built, including those already in the cache
     *
     * @psalm-suppress PossiblyUnusedReturnValue Production callers ignore the result; tests assert it.
     */
    public function warm(int $limit = self::MAX_USERS, ?string $version = null): int
    {
        $started = $this->durationClock->start();
        $version ??= $this->tableWriteVersion->of(['allocation_stats_projection']);
        $users = [null, ...$this->benchmarkingUsers()];

        $built = 0;
        $skipped = 0;
        $stopped = false;
        foreach ($users as $user) {
            if ($built >= $limit) {
                ++$skipped;
                continue;
            }
            if ($this->tableWriteVersion->of(['allocation_stats_projection']) !== $version) {
                $stopped = true;
                break;
            }

            [$request, $filter] = $this->defaultRequest($user);
            $this->reportBuilder->build($request, $user, $filter);
            ++$built;
        }

        $this->logger->info('benchmarking_cache.warmed', [
            'users' => \count($users),
            'built' => $built,
            'skipped_over_limit' => $skipped,
            'stopped_for_projection_change' => $stopped,
            'duration_ms' => $this->durationClock->elapsedMilliseconds($started),
            'memory_peak_mb' => round(memory_get_peak_usage(true) / 1_048_576, 1),
        ]);

        return $built;
    }

    /**
     * The request of the default view after the page's redirects, and its filter as the value resolver reads it.
     *
     * @return array{Request, StatisticsFilter}
     */
    private function defaultRequest(?User $user): array
    {
        $request = new Request();
        $filter = $this->filter($request, $user);
        for ($step = 0; $step < self::MAX_REDIRECT_STEPS; ++$step) {
            $redirect = $this->defaultResolver->maybeRedirectPayload($request, $user)
                ?? $this->publicScopeRedirector->maybeRedirectPayload($request, $filter);
            if (null === $redirect) {
                break;
            }
            $request = new Request($redirect['query']);
            $filter = $this->filter($request, $user);
        }

        return [$request, $filter];
    }

    /**
     * The filter of the request as {@see \App\Statistics\UI\Http\Controller\StatisticsFilterValueResolver} reads it.
     */
    private function filter(Request $request, ?User $user): StatisticsFilter
    {
        return $this->filterFactory->createFromInput($this->filterInputFactory->fromQuery($request->query, $user), $user);
    }

    /**
     * Owners and users with a Benchmarking grant who may use the benchmarking scope.
     *
     * @return list<User>
     */
    private function benchmarkingUsers(): array
    {
        $users = [];
        foreach ($this->hospitals->findAll() as $hospital) {
            $owner = $hospital->getOwner();
            if ($owner instanceof User && null !== $owner->getId()) {
                $users[(int) $owner->getId()] = $owner;
            }
            foreach ($this->grants->findForHospital($hospital) as $grant) {
                $user = $grant->getUser();
                if ($user instanceof User && null !== $user->getId() && HospitalPermissionMask::has($grant->getPermissions(), HospitalPermission::Benchmarking)) {
                    $users[(int) $user->getId()] = $user;
                }
            }
        }

        return array_values(array_filter($users, $this->hospitalAccess->canUseBenchmarkingScope(...)));
    }
}
