<?php

declare(strict_types=1);

namespace App\User\UI\Twig;

use App\User\Domain\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Attribute\AsTwigFunction;

/**
 * The one rule for showing the optional display name of a user (#462): signed-in viewers see it,
 * anonymous visitors (for example on the public blog) only see the username. The UserAvatar
 * component uses the same rule for its initials. A removed account (ADR 052) is "Deleted user" for everybody: neither
 * its id nor `deleted-<id>` is shown outside the admin.
 */
final readonly class UserDisplayNameExtension
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private Security $security,
        private TranslatorInterface $translator,
    ) {
    }

    #[AsTwigFunction('can_see_display_names')]
    public function canSeeDisplayNames(): bool
    {
        return $this->security->isGranted('IS_AUTHENTICATED_REMEMBERED');
    }

    /**
     * @psalm-suppress PossiblyUnusedMethod Called from Twig.
     */
    #[AsTwigFunction('is_removed_user')]
    public function isRemovedUser(?string $username): bool
    {
        return User::isRemovedUsername($username);
    }

    #[AsTwigFunction('user_display_name')]
    public function userDisplayName(?string $displayName, ?string $username): string
    {
        if (User::isRemovedUsername($username)) {
            return $this->translator->trans('user.deleted_user', [], 'user');
        }

        if (null !== $displayName && '' !== trim($displayName) && $this->canSeeDisplayNames()) {
            return $displayName;
        }

        return $username ?? '';
    }
}
