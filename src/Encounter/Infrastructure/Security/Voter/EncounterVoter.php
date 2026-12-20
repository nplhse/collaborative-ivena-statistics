<?php

declare(strict_types=1);

namespace App\Encounter\Infrastructure\Security\Voter;

use App\Allocation\Application\Service\HospitalPermissionAccess;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\HospitalPermission;
use App\Encounter\Application\Contract\EncounterAccessGrantRepositoryInterface;
use App\Encounter\Application\Security\EncounterAttribute;
use App\Encounter\Application\Security\EncounterGrantSubject;
use App\Encounter\Domain\Entity\EncounterAccessGrant;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Access to encounter data of one hospital (ADR 028).
 *
 * Every attribute needs ROLE_ENCOUNTER_BETA. ROLE_ADMIN counts as holding every grant action on
 * every hospital without a stored grant. Hospital ownership and hospital access grants never imply an
 * encounter grant. The key change is for the hospital owner or ROLE_ADMIN; no grant action allows it.
 * Impersonation needs no special case: the token carries the impersonated user's roles and grants.
 *
 * Grants per plugin (ADR 059, #2900): with an EncounterGrantSubject, the grant for all plugins of the hospital and the
 * grant for this plugin count, and their actions add up. With the Hospital alone, a grant for any plugin of the
 * hospital counts (data that belongs to no single plugin, such as the base data of an encounter). CHANGE_KEY and
 * MANAGE_GRANTS concern the whole hospital and ignore the plugin.
 *
 * @extends Voter<string, Hospital|EncounterGrantSubject>
 */
final class EncounterVoter extends Voter
{
    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
        private readonly EncounterAccessGrantRepositoryInterface $grantRepository,
        private readonly HospitalPermissionAccess $hospitalPermissionAccess,
    ) {
    }

    #[\Override]
    public function supportsAttribute(string $attribute): bool
    {
        return \in_array($attribute, EncounterAttribute::ALL, true);
    }

    #[\Override]
    public function supportsType(string $subjectType): bool
    {
        return is_a($subjectType, Hospital::class, true) || is_a($subjectType, EncounterGrantSubject::class, true);
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return ($subject instanceof Hospital || $subject instanceof EncounterGrantSubject) && $this->supportsAttribute($attribute);
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $hospital = $subject instanceof EncounterGrantSubject ? $subject->hospital : $subject;
        $plugin = $subject instanceof EncounterGrantSubject ? $subject : null;

        $user = $token->getUser();
        if (!$user instanceof User || null === $hospital->getId()) {
            return false;
        }

        if (!$this->accessDecisionManager->decide($token, [UserRole::ENCOUNTER_BETA])) {
            return false;
        }

        return match ($attribute) {
            EncounterAttribute::CHANGE_KEY,
            EncounterAttribute::MANAGE_GRANTS => $this->isOwner($user, $hospital) || $this->isAdmin($token),
            EncounterAttribute::UPLOAD,
            EncounterAttribute::VIEW_SOURCE_FILE,
            EncounterAttribute::DOWNLOAD_SOURCE_FILE,
            EncounterAttribute::REPROCESS_SOURCE_FILE,
            EncounterAttribute::DELETE_IMPORT => $this->grantAllows($token, $user, $hospital, $plugin, EncounterGrantAction::Upload),
            EncounterAttribute::REVIEW => $this->grantAllows($token, $user, $hospital, $plugin, EncounterGrantAction::Review),
            EncounterAttribute::VIEW_CASES => $this->grantAllows($token, $user, $hospital, $plugin, EncounterGrantAction::ViewCases),
            EncounterAttribute::VIEW_AGGREGATES => $this->hasAnyGrant($token, $user, $hospital, $plugin)
                && $this->hospitalPermissionAccess->hasPermission($user, (int) $hospital->getId(), HospitalPermission::Statistics),
            default => false,
        };
    }

    /**
     * Administrators hold every grant action implicitly (ADR 028).
     */
    private function grantAllows(TokenInterface $token, User $user, Hospital $hospital, ?EncounterGrantSubject $plugin, EncounterGrantAction $action): bool
    {
        return $this->isAdmin($token)
            || array_any($this->grants($user, $hospital, $plugin), static fn (EncounterAccessGrant $grant): bool => $grant->allows($action));
    }

    private function hasAnyGrant(TokenInterface $token, User $user, Hospital $hospital, ?EncounterGrantSubject $plugin): bool
    {
        return $this->isAdmin($token) || [] !== $this->grants($user, $hospital, $plugin);
    }

    /**
     * The grants that count: every grant of the hospital for a check with the Hospital alone; for a plugin the grant
     * for all plugins and the grant for this plugin; for data without plugin only the grant for all plugins.
     *
     * @return list<EncounterAccessGrant>
     */
    private function grants(User $user, Hospital $hospital, ?EncounterGrantSubject $plugin): array
    {
        $grants = $this->grantRepository->findForUserAndHospital($user, $hospital);
        if (!$plugin instanceof EncounterGrantSubject) {
            return $grants;
        }

        $pluginKey = $plugin->pluginKey;

        return array_values(array_filter(
            $grants,
            static fn (EncounterAccessGrant $grant): bool => null === $pluginKey ? $grant->coversAllPlugins() : $grant->appliesTo($pluginKey),
        ));
    }

    private function isOwner(User $user, Hospital $hospital): bool
    {
        $owner = $hospital->getOwner();

        return $owner instanceof User && null !== $user->getId() && $owner->getId() === $user->getId();
    }

    private function isAdmin(TokenInterface $token): bool
    {
        return $this->accessDecisionManager->decide($token, [UserRole::ADMIN]);
    }
}
