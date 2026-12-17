<?php

declare(strict_types=1);

namespace App\Tests\User\Integration\Twig;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;
use Twig\Environment;

/**
 * The account emails of the User context on the shared email layout (#1991). The transactional ones cannot be
 * switched off: their footer says why the email was sent and has no settings link.
 */
final class AccountEmailTemplatesTest extends KernelTestCase
{
    /**
     * @param array<string, mixed> $context
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('transactionalEmails')]
    public function testTransactionalEmailsHaveTheirButtonAndAFooterWithReasonButNoSettingsLink(string $template, array $context, string $url, string $reason): void
    {
        $email = $this->render($template, $context);

        self::assertSame($url, $email->filter('[data-testid="email-action"] a')->attr('href'));
        self::assertStringContainsString($reason, $email->filter('[data-testid="email-footer"]')->text());
        self::assertCount(0, $email->filter('[data-testid="email-footer-settings"]'));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string, string}>
     */
    public static function transactionalEmails(): iterable
    {
        yield 'login link' => [
            '@User/security/login_link_email.html.twig',
            ['loginLinkUrl' => 'https://example.test/login/check', 'lifetimeMinutes' => 15],
            'https://example.test/login/check',
            'because a sign-in link was requested for your account',
        ];
        yield 'password reset' => [
            '@User/reset_password/email.html.twig',
            ['resetToken' => new ResetPasswordToken('token', new \DateTimeImmutable('2026-12-01 13:00:00'), 1764590400), 'resetUrl' => 'https://example.test/reset/token'],
            'https://example.test/reset/token',
            'because a new password was requested for your account',
        ];
        yield 'email confirmation' => [
            '@User/registration/confirmation_email.html.twig',
            ['signedUrl' => 'https://example.test/verify', 'expiresAtMessageKey' => '%count% hour|%count% hours', 'expiresAtMessageData' => ['%count%' => 1]],
            'https://example.test/verify',
            'because this email address was given for an account',
        ];
        yield 'registration attempt' => [
            '@User/registration/registration_attempt_email.html.twig',
            ['username' => 'jdoe', 'passwordResetUrl' => 'https://example.test/reset', 'loginUrl' => 'https://example.test/login'],
            'https://example.test/reset',
            'because someone tried to create an account with this email address',
        ];
        yield 'email change notice' => [
            '@User/email/email_change_notice.html.twig',
            ['username' => 'jdoe', 'newEmail' => 'jdoe.new@example.test', 'passwordResetUrl' => 'https://example.test/reset'],
            'https://example.test/reset',
            'because a new email address was entered for your account',
        ];
    }

    public function testTheEmailChangeNoticeNamesTheNewAddress(): void
    {
        $email = $this->render('@User/email/email_change_notice.html.twig', [
            'username' => 'jdoe',
            'newEmail' => 'jdoe.new@example.test',
            'passwordResetUrl' => 'https://example.test/reset',
        ]);

        self::assertStringContainsString('Hello jdoe,', $email->text());
        self::assertStringContainsString('jdoe.new@example.test', $email->filter('[data-testid="email-highlight"]')->text());
        self::assertStringContainsString('If this was not you, someone else knows your password.', $email->text());
    }

    public function testTheRegistrationAttemptNamesTheExistingAccountAndLinksToTheSignIn(): void
    {
        $email = $this->render('@User/registration/registration_attempt_email.html.twig', [
            'username' => 'jdoe',
            'passwordResetUrl' => 'https://example.test/reset',
            'loginUrl' => 'https://example.test/login',
        ]);

        self::assertStringContainsString('Hello jdoe,', $email->text());
        self::assertStringContainsString('jdoe', $email->filter('[data-testid="email-highlight"]')->text());
        self::assertSame('https://example.test/login', $email->filter('[data-testid="email-secondary-link"] a')->attr('href'));
    }

    public function testTheWelcomeEmailListsTheNextStepsWithTheirLinks(): void
    {
        $email = $this->render('@User/participation/welcome_email.html.twig', [
            'greetingName' => 'Ada',
            'dashboardUrl' => 'https://example.test/',
            'emailTone' => 'success',
            'emailFooter' => ['text' => 'About your account.', 'settingsUrl' => null],
            'nextSteps' => [
                ['titleKey' => 'email.welcome.next_steps.explore.title', 'descriptionKey' => 'email.welcome.next_steps.explore.description', 'url' => 'https://example.test/explore'],
                ['titleKey' => 'email.welcome.next_steps.analysis.title', 'descriptionKey' => 'email.welcome.next_steps.analysis.description', 'url' => 'https://example.test/statistics/'],
            ],
        ]);

        self::assertStringContainsString('Hello Ada,', $email->text());
        self::assertSame(
            ['https://example.test/explore', 'https://example.test/statistics/'],
            $email->filter('[data-testid="email-steps"] a')->each(static fn (Crawler $link): ?string => $link->attr('href')),
        );
        self::assertSame('https://example.test/', $email->filter('[data-testid="email-action"] a')->attr('href'));
        self::assertStringContainsString('From version 1.0, you sign in with your email address only.', $email->text());
    }

    public function testTheRegistrationEmailForAdministratorsOffersTheParticipantRoleAndTheUserManagement(): void
    {
        $email = $this->render('@User/email/admin_user_registered.html.twig', [
            'title' => 'New user registration: jdoe',
            'username' => 'jdoe',
            'registeredAt' => new \DateTimeImmutable('2026-12-01 10:00:00'),
            'grantParticipantUrl' => 'https://example.test/grant',
            'userManagementUrl' => 'https://example.test/users/7',
            'emailFooter' => ['text' => 'Why you get this email.', 'settingsUrl' => 'https://example.test/settings/notifications?type=admin.user_registered'],
        ]);

        self::assertStringContainsString('jdoe', $email->filter('[data-testid="email-highlight"]')->text());
        self::assertSame('https://example.test/grant', $email->filter('[data-testid="email-action"] a')->attr('href'));
        self::assertSame('https://example.test/users/7', $email->filter('[data-testid="email-secondary-link"] a')->attr('href'));
        self::assertCount(1, $email->filter('[data-testid="email-footer-settings"]'));
    }

    /**
     * @param array<string, mixed> $context
     */
    private function render(string $template, array $context): Crawler
    {
        return new Crawler(self::getContainer()->get(Environment::class)->render($template, $context));
    }
}
