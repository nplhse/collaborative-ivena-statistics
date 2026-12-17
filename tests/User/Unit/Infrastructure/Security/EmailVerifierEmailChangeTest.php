<?php

declare(strict_types=1);

namespace App\Tests\User\Unit\Infrastructure\Security;

use App\Shared\Application\Locale\LocaleResolver;
use App\Shared\Infrastructure\Locale\LocaleCookieManager;
use App\Shared\Infrastructure\Mail\TransactionalMailer;
use App\Tests\User\Doubles\RecordingVerifyEmailHelper;
use App\User\Domain\Entity\User;
use App\User\Infrastructure\Security\EmailVerifier;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use SymfonyCasts\Bundle\VerifyEmail\Exception\WrongEmailVerifyException;
use SymfonyCasts\Bundle\VerifyEmail\Model\VerifyEmailSignatureComponents;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

/**
 * The email change link is bound to the pending address, and the current address gets a notice (#2712). The flow over
 * HTTP: EmailChangeTest.
 */
final class EmailVerifierEmailChangeTest extends TestCase
{
    public function testTheConfirmationIsSignedWithAndSentToThePendingAddress(): void
    {
        $helper = $this->createMock(VerifyEmailHelperInterface::class);
        $helper->expects($this->once())->method('generateSignature')
            ->with(EmailVerifier::EMAIL_CHANGE_ROUTE, '7', 'alice.new@example.test', ['id' => '7'])
            ->willReturn(new VerifyEmailSignatureComponents(new \DateTimeImmutable('2026-12-17 13:00:00'), 'https://example.test/verify/email-change?signed', 1765972800));
        $mailer = $this->createMock(TransactionalMailer::class);
        $mailer->expects($this->once())->method('sendVerificationEmail')
            ->with('alice.new@example.test', 'https://example.test/verify/email-change?signed');

        $this->verifier($helper, $mailer)->sendEmailChangeConfirmation($this->userWithPendingAddress());
    }

    public function testTheNoticeGoesToTheCurrentAddressAndNamesTheNewOne(): void
    {
        $mailer = $this->createMock(TransactionalMailer::class);
        $mailer->expects($this->once())->method('sendEmailChangeNoticeEmail')
            ->with('alice@example.test', 'alice', 'alice.new@example.test', 'https://example.test/app_forgot_password_request', 'de');

        $this->verifier($this->createStub(VerifyEmailHelperInterface::class), $mailer)->sendEmailChangeNotice($this->userWithPendingAddress());
    }

    public function testTheLinkIsCheckedAgainstThePendingAddress(): void
    {
        $helper = new RecordingVerifyEmailHelper();

        $this->verifier($helper, $this->createStub(TransactionalMailer::class))->handleEmailChangeConfirmation(Request::create('/verify/email-change'), $this->userWithPendingAddress());

        self::assertSame([['7', 'alice.new@example.test']], $helper->validated);
    }

    public function testWithoutAPendingAddressNoLinkIsValid(): void
    {
        $user = $this->userWithPendingAddress();
        $user->cancelEmailChange();
        $helper = new RecordingVerifyEmailHelper();

        try {
            $this->verifier($helper, $this->createStub(TransactionalMailer::class))->handleEmailChangeConfirmation(Request::create('/verify/email-change'), $user);
            self::fail('A link without a pending address must be refused.');
        } catch (WrongEmailVerifyException) {
        }

        self::assertSame([], $helper->validated);
    }

    public function testWithoutAPendingAddressNothingIsSent(): void
    {
        $user = $this->userWithPendingAddress();
        $user->cancelEmailChange();
        $mailer = $this->createMock(TransactionalMailer::class);
        $mailer->expects($this->never())->method('sendVerificationEmail');
        $mailer->expects($this->never())->method('sendEmailChangeNoticeEmail');
        $verifier = $this->verifier($this->createStub(VerifyEmailHelperInterface::class), $mailer);

        foreach ([$verifier->sendEmailChangeConfirmation(...), $verifier->sendEmailChangeNotice(...)] as $send) {
            try {
                $send($user);
                self::fail('Without a pending address nothing may be sent.');
            } catch (\LogicException) {
            }
        }
    }

    private function verifier(VerifyEmailHelperInterface $helper, TransactionalMailer $mailer): EmailVerifier
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(static fn (string $route): string => 'https://example.test/'.$route);

        return new EmailVerifier($helper, $mailer, $urlGenerator, new LocaleResolver(new LocaleCookieManager(new MockClock('2026-12-17 12:00:00'))));
    }

    private function userWithPendingAddress(): User
    {
        $user = new User()->setUsername('alice')->setEmail('alice@example.test')->setIsVerified(true)->setLocale('de');
        new \ReflectionProperty(User::class, 'id')->setValue($user, 7);
        $user->requestEmailChange('alice.new@example.test');

        return $user;
    }
}
