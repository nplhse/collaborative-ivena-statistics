<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Security;

use App\User\Domain\Entity\User;
use App\User\Infrastructure\Security\AccountLock\AccountLock;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * Makes a refused sign-in of an existing account take as long as a wrong password (#2807). Disabled, unverified and
 * locked accounts are refused before CheckCredentialsListener checks the password; without this listener they answer
 * faster, and the time would tell whether an address belongs to such an account. The presented password is hashed
 * once, as Symfony's UserNotFoundPasswordCheckListener (same priority, registered first) does for unknown users; the
 * checks after it keep their order and their messages.
 */
final readonly class RejectedSignInTimingListener
{
    public function __construct(
        private PasswordHasherFactoryInterface $hasherFactory,
        private AccountLock $accountLock,
    ) {
    }

    /**
     * Runs before the user checker (256) and the account lock (255).
     */
    #[AsEventListener(priority: 257)]
    public function onCheckPassport(CheckPassportEvent $event): void
    {
        $passport = $event->getPassport();
        if (!$event->getAuthenticator() instanceof LoginFormAuthenticator || !$passport->hasBadge(PasswordCredentials::class)) {
            return;
        }

        $credentials = $passport->getBadge(PasswordCredentials::class);
        // An empty password is refused without a hash in CheckCredentialsListener as well.
        if (!$credentials instanceof PasswordCredentials || $credentials->isResolved() || '' === $credentials->getPassword()) {
            return;
        }

        // Unknown users: UserNotFoundPasswordCheckListener has hashed the password and thrown already.
        $user = $passport->getUser();
        if ($user instanceof User && (!$user->isEnabled() || !$user->isVerified() || $this->accountLock->isLocked($user))) {
            $this->hash($credentials->getPassword());
        }
    }

    private function hash(string $password): void
    {
        try {
            $this->hasherFactory->getPasswordHasher(User::class)->hash($password);
        } catch (\RuntimeException) {
            // Like CheckCredentialsListener: no hasher, or a password too long to be hashed.
        }
    }
}
