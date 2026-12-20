<?php

declare(strict_types=1);

namespace App\Encounter\Infrastructure\Security;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Application\Contract\EncounterAccessGrantRepositoryInterface;
use App\Encounter\Domain\Entity\EncounterAccessGrant;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Whether a stored user may upload encounter files of a plugin for a hospital, outside a request (ADR 028): the
 * same rule as EncounterVoter::UPLOAD with EncounterGrantSubject (beta role, and an UPLOAD grant for all plugins or
 * for this plugin, or ROLE_ADMIN). Without plugin key (a schema whose plugin was removed) only a grant for all plugins
 * counts. An import is processed as its creator, so the worker checks the creator again before every run.
 */
final readonly class EncounterUploadPermission
{
    public function __construct(
        private RoleHierarchyInterface $roleHierarchy,
        private EncounterAccessGrantRepositoryInterface $grantRepository,
    ) {
    }

    public function allows(User $user, Hospital $hospital, ?string $pluginKey): bool
    {
        $roles = $this->roleHierarchy->getReachableRoleNames($user->getRoles());
        if (!\in_array(UserRole::ENCOUNTER_BETA, $roles, true)) {
            return false;
        }

        if (\in_array(UserRole::ADMIN, $roles, true)) {
            return true;
        }

        return array_any(
            $this->grantRepository->findForUserAndHospital($user, $hospital),
            static fn (EncounterAccessGrant $grant): bool => (null === $pluginKey ? $grant->coversAllPlugins() : $grant->appliesTo($pluginKey))
                && $grant->allows(EncounterGrantAction::Upload),
        );
    }
}
