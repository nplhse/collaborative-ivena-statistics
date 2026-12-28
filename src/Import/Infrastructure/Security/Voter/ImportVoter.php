<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Security\Voter;

use App\Allocation\Application\Service\HospitalPermissionAccess;
use App\Import\Application\Service\ImportFileStorage;
use App\Import\Application\Service\ImportListAccess;
use App\Import\Application\Service\ImportRunPermissionCheck;
use App\Import\Application\Service\ImportTypeExtensionRegistry;
use App\Import\Domain\Entity\Import;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * @extends Voter<string, Import>
 */
final class ImportVoter extends Voter
{
    public const string VIEW = 'VIEW';

    public const string DELETE = 'DELETE';

    public const string DOWNLOAD_SOURCE = 'DOWNLOAD_SOURCE';

    public const string REPROCESS = 'REPROCESS';

    public function __construct(
        private readonly ImportListAccess $importListAccess,
        private readonly HospitalPermissionAccess $hospitalPermissionAccess,
        private readonly ImportRunPermissionCheck $runPermissionCheck,
        private readonly ImportFileStorage $fileStorage,
        private readonly ImportTypeExtensionRegistry $typeExtensions,
    ) {
    }

    #[\Override]
    public function supportsType(string $subjectType): bool
    {
        return is_a($subjectType, Import::class, true);
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $subject instanceof Import && \in_array($attribute, [self::VIEW, self::DELETE, self::DOWNLOAD_SOURCE, self::REPROCESS], true);
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        // Types owned by another context decide access themselves (`import.type_extension`), for example
        // encounter imports with the encounter grants (ADR 028).
        $extension = $this->typeExtensions->for($subject->getType());
        if ($extension instanceof \App\Import\Application\Contracts\ImportTypeExtensionInterface) {
            return $extension->vote($attribute, $subject, $token);
        }

        $hospitalId = $subject->getHospital()?->getId();

        if (self::VIEW === $attribute) {
            if (null === $hospitalId) {
                return false;
            }

            return $this->importListAccess->canAccessImportHospital($user, $hospitalId);
        }

        if (self::DOWNLOAD_SOURCE === $attribute) {
            return $this->canDownloadSource($subject, $user, $hospitalId);
        }

        if (self::REPROCESS === $attribute) {
            // The run needs the import permission of the user who starts it (#2545) and reads the stored file.
            return $this->canManage($subject, $user, $hospitalId)
                && !$this->runPermissionCheck->failureForReprocess($subject, $user) instanceof \App\Import\Domain\Enum\ImportRunReasonCode
                && $this->fileStorage->exists($subject->getFilePath());
        }

        return $this->canManage($subject, $user, $hospitalId);
    }

    /**
     * Source files hold the IVENA free text and the case number in clear, so only administrators and the owner of
     * the import's hospital may download them (#1569), not the creator or other grantees. The file of an import copied
     * from another hospital also holds the rows of that hospital (#3287), so the owner needs to have created the copy
     * from their own upload (#3403).
     */
    private function canDownloadSource(Import $subject, User $user, ?int $hospitalId): bool
    {
        $hospital = $subject->getHospital();
        if (!$hospital instanceof \App\Allocation\Domain\Entity\Hospital || null === $hospitalId) {
            return false;
        }

        if (\in_array(UserRole::ADMIN, $user->getRoles(), true)) {
            return $this->importListAccess->canAccessImportHospital($user, $hospitalId);
        }

        if (!$this->hospitalPermissionAccess->isOwner($user, $hospital)) {
            return false;
        }

        return !$subject->isCopiedFromOtherHospital() || $subject->getCreatedBy()?->getId() === $user->getId();
    }

    /**
     * Delete and reprocess: admins, the hospital owner, and the creator while they can access the hospital.
     */
    private function canManage(Import $subject, User $user, ?int $hospitalId): bool
    {
        if (\in_array(UserRole::ADMIN, $user->getRoles(), true)) {
            return true;
        }

        $hospital = $subject->getHospital();
        if (!$hospital instanceof \App\Allocation\Domain\Entity\Hospital || null === $hospitalId) {
            return false;
        }

        if ($this->hospitalPermissionAccess->isOwner($user, $hospital)) {
            return true;
        }

        if (!$this->importListAccess->canAccessImportHospital($user, $hospitalId)) {
            return false;
        }

        $createdBy = $subject->getCreatedBy();

        return $createdBy instanceof User && $createdBy->getId() === $user->getId();
    }
}
