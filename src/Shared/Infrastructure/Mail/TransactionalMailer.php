<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Mail;

use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;

interface TransactionalMailer
{
    /**
     * @param array<string, mixed> $expiresAtMessageData
     */
    public function sendVerificationEmail(
        string $recipientEmail,
        string $signedUrl,
        string $expiresAtMessageKey,
        array $expiresAtMessageData,
        string $homepageUrl,
        string $locale,
    ): void;

    public function sendPasswordResetEmail(
        string $recipientEmail,
        ResetPasswordToken $resetToken,
        string $locale,
    ): void;

    /**
     * One-time login link (#1355); `$lifetimeMinutes` is shown in the mail.
     */
    public function sendLoginLinkEmail(
        string $recipientEmail,
        string $loginLinkUrl,
        int $lifetimeMinutes,
        string $locale,
    ): void;

    /**
     * Someone tried to register with the address of an existing account (#936); the registration form answers as for
     * a new address, the account owner learns about it here.
     */
    public function sendRegistrationAttemptEmail(
        string $recipientEmail,
        string $username,
        string $passwordResetUrl,
        string $loginUrl,
        string $locale,
    ): void;

    /**
     * Tells the current address that a new one was entered for the account (#2712); the change takes effect only once
     * the new address is confirmed.
     */
    public function sendEmailChangeNoticeEmail(
        string $recipientEmail,
        string $username,
        string $newEmail,
        string $passwordResetUrl,
        string $locale,
    ): void;
}
