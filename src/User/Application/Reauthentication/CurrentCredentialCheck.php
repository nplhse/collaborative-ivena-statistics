<?php

declare(strict_types=1);

namespace App\User\Application\Reauthentication;

use App\User\Domain\Entity\User;
use Scheb\TwoFactorBundle\Security\TwoFactor\Backup\BackupCodeManagerInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Asks the signed-in person for their current password and, when two-factor authentication is on, a TOTP or backup
 * code before an irreversible action: the removal of the own account (#1575) and the removal of a hospital's data
 * (#2515, ADR 052). Every check takes one attempt of the per-account limit `account_deletion_attempt`, which both
 * actions share; over the limit nothing is checked. A backup code is used up when it confirms the action together with
 * the right password (#2528); it is removed and stored through the same backup code manager as at the sign-in.
 */
final readonly class CurrentCredentialCheck
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private UserPasswordHasherInterface $passwordHasher,
        private TotpAuthenticatorInterface $totpAuthenticator,
        private BackupCodeManagerInterface $backupCodeManager,
        #[Autowire(service: 'limiter.account_deletion_attempt')]
        private RateLimiterFactoryInterface $attemptLimiter,
    ) {
    }

    /** The code is only read when the person has two-factor authentication on. */
    public function check(User $user, ?string $password, ?string $code): CurrentCredentialCheckResult
    {
        if (!$this->attemptLimiter->create((string) $user->getId())->consume()->isAccepted()) {
            return CurrentCredentialCheckResult::tooManyAttempts();
        }

        $passwordValid = null !== $password && $this->passwordHasher->isPasswordValid($user, $password);

        $codeValid = true;
        if ($user->isTotpAuthenticationEnabled()) {
            $code = trim((string) $code);
            $codeValid = $this->totpAuthenticator->checkCode($user, $code);
            if (!$codeValid && $this->backupCodeManager->isBackupCode($user, $code)) {
                $codeValid = true;
                if ($passwordValid) {
                    $this->backupCodeManager->invalidateBackupCode($user, $code);
                }
            }
        }

        return CurrentCredentialCheckResult::checked($passwordValid, $codeValid);
    }
}
