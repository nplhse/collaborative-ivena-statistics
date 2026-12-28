<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Mail;

use App\Shared\Infrastructure\Mail\MailConfig;
use App\Shared\Infrastructure\Mail\SymfonyTransactionalMailer;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;

final class SymfonyTransactionalMailerTest extends TestCase
{
    /** @var list<TemplatedEmail> */
    private array $sent = [];

    public function testTheVerificationEmailGoesFromTheConfiguredSenderInTheRecipientsLanguage(): void
    {
        $mailer = $this->mailer();

        $mailer->sendVerificationEmail('user@example.test', 'https://example.test/verify', 'key', ['%count%' => 1], 'https://example.test/', 'de');

        $email = $this->onlySentEmail();
        self::assertEquals([new Address('no-reply@example.test', 'Test App')], $email->getFrom());
        self::assertSame(['user@example.test'], $this->addresses($email->getTo()));
        self::assertSame('email.verify.title [de]', $email->getSubject());
        self::assertSame('de', $email->getLocale());
        self::assertSame('@User/registration/confirmation_email.html.twig', $email->getHtmlTemplate());
        self::assertSame([
            'signedUrl' => 'https://example.test/verify',
            'expiresAtMessageKey' => 'key',
            'expiresAtMessageData' => ['%count%' => 1],
            'homepageUrl' => 'https://example.test/',
        ], $email->getContext());
    }

    public function testThePasswordResetEmailLinksToTheAbsoluteResetUrl(): void
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(
            static fn (string $route, array $parameters, int $type): string => sprintf('https://example.test/%s/%s/%d', $route, (string) $parameters['token'], $type),
        );
        $token = new ResetPasswordToken('selector_verifier', new \DateTimeImmutable('2026-11-27 11:00:00'), 1764237600);

        $this->mailer(urlGenerator: $urlGenerator)->sendPasswordResetEmail('reset@example.test', $token, 'de');

        $email = $this->onlySentEmail();
        self::assertSame(['reset@example.test'], $this->addresses($email->getTo()));
        self::assertSame('email.reset_password.title [de]', $email->getSubject());
        self::assertSame('@User/reset_password/email.html.twig', $email->getHtmlTemplate());
        self::assertSame(
            'https://example.test/app_reset_password/selector_verifier/'.UrlGeneratorInterface::ABSOLUTE_URL,
            $email->getContext()['resetUrl'] ?? null,
        );
        self::assertSame($token, $email->getContext()['resetToken'] ?? null);
    }

    public function testTheLoginLinkEmailPassesTheLinkAndItsLifetimeToTheTemplate(): void
    {
        $mailer = $this->mailer();

        $mailer->sendLoginLinkEmail('link@example.test', 'https://example.test/login/link/check?user=link', 15, 'en');

        $email = $this->onlySentEmail();
        self::assertSame(['link@example.test'], $this->addresses($email->getTo()));
        self::assertSame('email.login_link.title [en]', $email->getSubject());
        self::assertSame('@User/security/login_link_email.html.twig', $email->getHtmlTemplate());
        self::assertSame(['loginLinkUrl' => 'https://example.test/login/link/check?user=link', 'lifetimeMinutes' => 15], $email->getContext());
    }

    public function testTheRegistrationAttemptEmailPassesTheUsernameAndBothLinksToTheTemplate(): void
    {
        $mailer = $this->mailer();

        $mailer->sendRegistrationAttemptEmail('taken@example.test', 'alice', 'https://example.test/reset', 'https://example.test/login', 'de');

        $email = $this->onlySentEmail();
        self::assertSame(['taken@example.test'], $this->addresses($email->getTo()));
        self::assertSame('email.registration_attempt.title [de]', $email->getSubject());
        self::assertSame('@User/registration/registration_attempt_email.html.twig', $email->getHtmlTemplate());
        self::assertSame(
            ['username' => 'alice', 'passwordResetUrl' => 'https://example.test/reset', 'loginUrl' => 'https://example.test/login'],
            $email->getContext(),
        );
    }

    public function testTheEmailChangeNoticePassesTheNewAddressToTheTemplate(): void
    {
        $mailer = $this->mailer();

        $mailer->sendEmailChangeNoticeEmail('old@example.test', 'alice', 'new@example.test', 'https://example.test/reset', 'de');

        $email = $this->onlySentEmail();
        self::assertSame(['old@example.test'], $this->addresses($email->getTo()));
        self::assertSame('email.email_change_notice.title [de]', $email->getSubject());
        self::assertSame('@User/email/email_change_notice.html.twig', $email->getHtmlTemplate());
        self::assertSame(
            ['username' => 'alice', 'newEmail' => 'new@example.test', 'passwordResetUrl' => 'https://example.test/reset'],
            $email->getContext(),
        );
    }

    public function testAConfiguredReplyToIsSet(): void
    {
        $mailer = $this->mailer(replyTo: 'support@example.test');

        $mailer->sendLoginLinkEmail('link@example.test', 'https://example.test/link', 15, 'en');

        self::assertSame(['support@example.test'], $this->addresses($this->onlySentEmail()->getReplyTo()));
    }

    public function testWithoutAConfiguredReplyToNoneIsSet(): void
    {
        $mailer = $this->mailer();

        $mailer->sendLoginLinkEmail('link@example.test', 'https://example.test/link', 15, 'en');

        self::assertSame([], $this->onlySentEmail()->getReplyTo());
    }

    private function mailer(?UrlGeneratorInterface $urlGenerator = null, string $replyTo = ''): SymfonyTransactionalMailer
    {
        $transport = $this->createStub(MailerInterface::class);
        $transport->method('send')->willReturnCallback(function (TemplatedEmail $email): void {
            $this->sent[] = $email;
        });
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static fn (string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string => sprintf('%s [%s]', $id, (string) $locale),
        );

        return new SymfonyTransactionalMailer(
            $transport,
            new MailConfig(fromEmail: 'no-reply@example.test', fromName: 'Test App', appName: 'Test App', replyTo: $replyTo),
            $urlGenerator ?? $this->createStub(UrlGeneratorInterface::class),
            $translator,
        );
    }

    private function onlySentEmail(): TemplatedEmail
    {
        self::assertCount(1, $this->sent);

        return $this->sent[0];
    }

    /**
     * @param list<Address> $addresses
     *
     * @return list<string>
     */
    private function addresses(array $addresses): array
    {
        return array_map(static fn (Address $address): string => $address->getAddress(), $addresses);
    }
}
