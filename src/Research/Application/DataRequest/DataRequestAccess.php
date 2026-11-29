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

/**
 * Who may read, write and do what on a data extract request (ADR 045), decided from the user's roles and the state of
 * the request alone. The services and DataRequestVoter ask here; they keep what needs the database or the workflow.
 *
 * Timeline levels:
 * - Administrators read and write every level.
 * - Board members who are neither the applicant nor excluded read and write every level.
 * - The applicant reads and writes private and public entries.
 * - Everyone else who may see the request reads public entries and writes nothing.
 * - Nobody writes before the request was submitted for the first time.
 */
final class DataRequestAccess
{
    /** @return list<Visibility> */
    public static function readableLevels(User $user, DataRequest $request): array
    {
        if (self::isAdmin($user) || self::isActiveBoardMember($user, $request)) {
            return Visibility::cases();
        }

        return $request->isRequestedBy($user) ? [Visibility::Private, Visibility::Public] : [Visibility::Public];
    }

    /** @return list<Visibility> */
    public static function writableLevels(User $user, DataRequest $request): array
    {
        if (!$request->wasSubmitted()) {
            return [];
        }

        if (self::isAdmin($user) || self::isActiveBoardMember($user, $request)) {
            return Visibility::cases();
        }

        return $request->isRequestedBy($user) ? [Visibility::Private, Visibility::Public] : [];
    }

    public static function canComment(User $user, DataRequest $request): bool
    {
        return [] !== self::writableLevels($user, $request);
    }

    /** Board members and administrators who may do the formal check: not the applicant, not excluded. */
    public static function canCheck(User $actor, DataRequest $request): bool
    {
        return (self::isBoardMember($actor) || self::isAdmin($actor))
            && !$request->isRequestedBy($actor)
            && !$request->isExcluded($actor);
    }

    /**
     * Board members an administrator may record an exclusion for: not the applicant, not excluded yet.
     *
     * @param list<User> $boardMembers
     *
     * @return list<User>
     */
    public static function excludableMembers(DataRequest $request, array $boardMembers): array
    {
        return array_values(array_filter(
            $boardMembers,
            static fn (User $member): bool => !$request->isRequestedBy($member) && !$request->isExcluded($member),
        ));
    }

    /** Administrators, once the request is approved. */
    public static function canManageQueries(User $user, DataRequest $request): bool
    {
        return self::isAdmin($user) && DataRequestStatus::Approved === $request->getStatus();
    }

    /**
     * Administrators, for an approved request with an applicant, when at least one query passes the check and no other
     * release is open; queries that do not pass are left out of the release.
     */
    public static function canRelease(User $user, DataRequest $request, \DateTimeImmutable $now): bool
    {
        if (!self::isAdmin($user) || DataRequestStatus::Approved !== $request->getStatus() || !$request->getRequester() instanceof User) {
            return false;
        }

        return array_any($request->getQueries(), static fn (DataRequestQuery $query): bool => $query->getCurrentVersion()->passesCheck())
            && array_all($request->getReleases(), static fn (DataRequestRelease $release): bool => !$release->isOpenAt($now));
    }

    /** Administrators, while the release is active (its export was not started). */
    public static function canRevoke(User $user, DataRequestRelease $release): bool
    {
        return self::isAdmin($user) && ReleaseStatus::Active === $release->getStatus();
    }

    /** Administrators, once the release has a run; whether the run failed, the run itself checks. */
    public static function canRetry(User $user, DataRequestRelease $release): bool
    {
        return self::isAdmin($user) && $release->getRun() instanceof DataRequestExportRun;
    }

    /** The recipient and administrators, during the download period. */
    public static function canDownload(User $user, DataRequestExportRun $run, \DateTimeImmutable $now): bool
    {
        return ($run->getRelease()->isFor($user) || self::isAdmin($user)) && $run->isDownloadableAt($now);
    }

    private static function isActiveBoardMember(User $user, DataRequest $request): bool
    {
        return self::isBoardMember($user) && !$request->isRequestedBy($user) && !$request->isExcluded($user);
    }

    private static function isBoardMember(User $user): bool
    {
        return \in_array(UserRole::BOARD_MEMBER, $user->getRoles(), true);
    }

    private static function isAdmin(User $user): bool
    {
        return \in_array(UserRole::ADMIN, $user->getRoles(), true);
    }
}
