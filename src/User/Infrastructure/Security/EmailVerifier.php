<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Security;

use App\Shared\Application\Locale\LocaleResolver;
use App\Shared\Infrastructure\Mail\TransactionalMailer;
use App\User\Domain\Entity\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use SymfonyCasts\Bundle\VerifyEmail\Exception\VerifyEmailExceptionInterface;
use SymfonyCasts\Bundle\VerifyEmail\Exception\WrongEmailVerifyException;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

final readonly class EmailVerifier
{
    public const string EMAIL_CHANGE_ROUTE = 'app_verify_email_change';

    /** @psalm-suppress PossiblyUnusedMethod */
    public function __construct(
        private VerifyEmailHelperInterface $verifyEmailHelper,
        private TransactionalMailer $transactionalMailer,
        private UrlGeneratorInterface $urlGenerator,
        private LocaleResolver $localeResolver,
    ) {
    }

    public function sendEmailConfirmation(string $verifyRouteName, User $user): void
    {
        $email = $user->getEmail();
        if (null === $email || '' === $email) {
            throw new \LogicException('User must have an email before verification can be sent.');
        }

        $this->sendConfirmationTo($email, $verifyRouteName, $user);
    }

    /**
     * The link is signed with the pending address (#2712), so it cannot confirm an address entered later.
     */
    public function sendEmailChangeConfirmation(User $user): void
    {
        $pendingEmail = $user->getPendingEmail()
            ?? throw new \LogicException('User must have a pending email before its confirmation can be sent.');

        $this->sendConfirmationTo($pendingEmail, self::EMAIL_CHANGE_ROUTE, $user);
    }

    /**
     * Tells the current address about the change (#2712), so the owner notices when someone else moves the account.
     */
    public function sendEmailChangeNotice(User $user): void
    {
        $email = $user->getEmail() ?? throw new \LogicException('An existing account has no email address.');
        $pendingEmail = $user->getPendingEmail()
            ?? throw new \LogicException('User must have a pending email before the notice can be sent.');

        $this->transactionalMailer->sendEmailChangeNoticeEmail(
            $email,
            $user->getUserIdentifier(),
            $pendingEmail,
            $this->urlGenerator->generate('app_forgot_password_request', [], UrlGeneratorInterface::ABSOLUTE_URL),
            $this->localeResolver->resolveForUser($user),
        );
    }

    public function handleEmailConfirmation(Request $request, User $user): void
    {
        $email = $user->getEmail();
        if (null === $email || '' === $email) {
            throw new \LogicException('User must have an email before verification can be validated.');
        }

        $this->verifyEmailHelper->validateEmailConfirmationFromRequest($request, (string) $user->getId(), $email);
    }

    /**
     * @throws VerifyEmailExceptionInterface also when the change was cancelled or replaced since the link was sent
     */
    public function handleEmailChangeConfirmation(Request $request, User $user): void
    {
        $pendingEmail = $user->getPendingEmail() ?? throw new WrongEmailVerifyException();

        $this->verifyEmailHelper->validateEmailConfirmationFromRequest($request, (string) $user->getId(), $pendingEmail);
    }

    private function sendConfirmationTo(string $email, string $verifyRouteName, User $user): void
    {
        $signatureComponents = $this->verifyEmailHelper->generateSignature(
            $verifyRouteName,
            (string) $user->getId(),
            $email,
            ['id' => (string) $user->getId()]
        );

        $this->transactionalMailer->sendVerificationEmail(
            $email,
            $signatureComponents->getSignedUrl(),
            $signatureComponents->getExpirationMessageKey(),
            $signatureComponents->getExpirationMessageData(),
            $this->urlGenerator->generate('app_default', [], UrlGeneratorInterface::ABSOLUTE_URL),
            $this->localeResolver->resolveForUser($user),
        );
    }
}
