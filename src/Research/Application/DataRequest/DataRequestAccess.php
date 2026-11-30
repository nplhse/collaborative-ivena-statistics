<?php

declare(strict_types=1);

namespace App\Research\Application\DataRequest;

use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Entity\DataRequestExportRun;
use App\Research\Domain\Entity\DataRequestQuery;
use App\Research\Domain\Entity\DataRequestRelease;
use App\Research\Domain\Enum\DataRequestStatus;
use App\Research\Domain\Enum\ReleaseStatus;
use App\Research\Domain\Enum\Visibility;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Who may read, write and do what on a data extract request (ADR 045), decided from the user's roles and the state of
 * the request alone. The services and DataRequestVoter ask here; they keep what needs the database or the workflow.
 * Roles follow the role hierarchy (`security.role_hierarchy`), like `isGranted()`: a role that inherits ROLE_ADMIN or
 * ROLE_BOARD_MEMBER counts as that role.
 *
 * Timeline levels:
 * - Administrators read and write every level.
 * - Board members who are neither the applicant nor excluded read and write every level.
 * - The applicant reads and writes private and public entries.
 * - Everyone else who may see the request reads public entries and writes nothing.
 * - Nobody writes before the request was submitted for the first time.
 */
final readonly class DataRequestAccess
{
    /** @psalm-suppress PossiblyUnusedMethod Autowired. */
    public function __construct(
        private RoleHierarchyInterface $roleHierarchy,
    ) {
    }

    /** @return list<Visibility> */
    public function readableLevels(User $user, DataRequest $request): array
    {
        if ($this->isAdmin($user) || $this->isActiveBoardMember($user, $request)) {
            return Visibility::cases();
        }

        return $request->isRequestedBy($user) ? [Visibility::Private, Visibility::Public] : [Visibility::Public];
    }

    /** @return list<Visibility> */
    public function writableLevels(User $user, DataRequest $request): array
    {
        if (!$request->wasSubmitted()) {
            return [];
        }

        if ($this->isAdmin($user) || $this->isActiveBoardMember($user, $request)) {
            return Visibility::cases();
        }

        return $request->isRequestedBy($user) ? [Visibility::Private, Visibility::Public] : [];
    }

    public function canComment(User $user, DataRequest $request): bool
    {
        return [] !== $this->writableLevels($user, $request);
    }

    /** Board members and administrators who may do the formal check: not the applicant, not excluded. */
    public function canCheck(User $actor, DataRequest $request): bool
    {
        return ($this->isBoardMember($actor) || $this->isAdmin($actor))
            && !$request->isRequestedBy($actor)
            && !$request->isExcluded($actor);
    }

    /**
     * Board members who are neither the applicant nor excluded: those an administrator may record an exclusion for, and
     * those eligible in a new review round.
     *
     * @param list<User> $boardMembers
     *
     * @return list<User>
     */
    public function excludableMembers(DataRequest $request, array $boardMembers): array
    {
        return array_values(array_filter(
            $boardMembers,
            static fn (User $member): bool => !$request->isRequestedBy($member) && !$request->isExcluded($member),
        ));
    }

    /** Administrators, once the request is approved. */
    public function canManageQueries(User $user, DataRequest $request): bool
    {
        return $this->isAdmin($user) && DataRequestStatus::Approved === $request->getStatus();
    }

    /**
     * Administrators, for an approved request with an applicant, when at least one query passes the check and no other
     * release is open; queries that do not pass are left out of the release.
     */
    public function canRelease(User $user, DataRequest $request, \DateTimeImmutable $now): bool
    {
        if (!$this->isAdmin($user) || DataRequestStatus::Approved !== $request->getStatus() || !$request->getRequester() instanceof User) {
            return false;
        }

        return array_any($request->getQueries(), static fn (DataRequestQuery $query): bool => $query->getCurrentVersion()->passesCheck())
            && array_all($request->getReleases(), static fn (DataRequestRelease $release): bool => !$release->isOpenAt($now));
    }

    /** Administrators, while the release is active (its export was not started). */
    public function canRevoke(User $user, DataRequestRelease $release): bool
    {
        return $this->isAdmin($user) && ReleaseStatus::Active === $release->getStatus();
    }

    /** Administrators, once the release has a run; whether the run failed, the run itself checks. */
    public function canRetry(User $user, DataRequestRelease $release): bool
    {
        return $this->isAdmin($user) && $release->getRun() instanceof DataRequestExportRun;
    }

    /** The recipient and administrators, during the download period. */
    public function canDownload(User $user, DataRequestExportRun $run, \DateTimeImmutable $now): bool
    {
        return ($run->getRelease()->isFor($user) || $this->isAdmin($user)) && $run->isDownloadableAt($now);
    }

    private function isActiveBoardMember(User $user, DataRequest $request): bool
    {
        return $this->isBoardMember($user) && !$request->isRequestedBy($user) && !$request->isExcluded($user);
    }

    public function isBoardMember(User $user): bool
    {
        return $this->hasRole($user, UserRole::BOARD_MEMBER);
    }

    public function isAdmin(User $user): bool
    {
        return $this->hasRole($user, UserRole::ADMIN);
    }

    private function hasRole(User $user, string $role): bool
    {
        return \in_array($role, $this->roleHierarchy->getReachableRoleNames($user->getRoles()), true);
    }
}
