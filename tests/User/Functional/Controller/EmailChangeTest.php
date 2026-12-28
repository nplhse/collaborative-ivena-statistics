<?php

declare(strict_types=1);

namespace App\Tests\User\Functional\Controller;

use App\Tests\Support\Browser\CookieConsentTestHelper;
use App\Tests\Support\Security\PasswordLogin;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Zenstruck\Foundry\Attribute\ResetDatabase;

use function Zenstruck\Foundry\Persistence\refresh;

/**
 * Changing the email address in the settings (#2712): the new address waits until its link is opened, the current
 * one keeps working and gets a notice. The entity rules: UserEmailChangeTest; the signature: EmailVerifierEmailChangeTest.
 */
#[ResetDatabase]
final class EmailChangeTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use CookieConsentTestHelper;

    public function testTheCurrentAddressKeepsWorkingUntilTheLinkIsOpened(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-17 08:00:00'));
        $client = self::createClient();
        $client->followRedirects(false);
        UserFactory::createOne(['username' => 'alice', 'email' => 'alice@example.test', 'isVerified' => true, 'locale' => 'en']);
        $this->acceptEssentialCookiesOnly($client);
        $this->signInWithForm($client, 'alice@example.test');

        $this->requestChange($client, 'alice.new@example.test');

        self::assertEmailCount(2);
        $notice = $this->lastMailTo('alice@example.test');
        self::assertSame('Your email address is being changed', $notice->getSubject());
        self::assertStringContainsString('alice.new@example.test', (string) $notice->getHtmlBody());
        $link = $this->linkInMail('alice.new@example.test');
        $this->followAll($client);
        self::assertRouteSame('app_settings_email');
        self::assertSelectorTextContains('[data-testid="settings-email-pending"]', 'alice.new@example.test');
        $user = $this->alice();
        self::assertSame('alice@example.test', $user->getEmail());
        self::assertTrue($user->isVerified());

        $this->logoutFrom($client);
        $this->followAll($client);
        $this->signInWithForm($client, 'alice.new@example.test');
        self::assertRouteSame('app_login', [], 'the pending address does not sign in');
        $this->signInWithForm($client, 'alice@example.test');
        self::assertRouteSame('app_default');

        // Two hours later the password is asked for again, and the account is still accepted.
        self::mockTime(new \DateTimeImmutable('2026-12-17 10:30:00'));
        $client->request(Request::METHOD_GET, '/settings/email');
        $this->followAll($client);
        self::assertRouteSame('app_login');
        $client->submit($client->getCrawler()->selectButton('Continue')->form(['login[password]' => 'password']));
        $this->followAll($client);
        self::assertRouteSame('app_settings_email');

        $client->request(Request::METHOD_GET, $link);
        $this->followAll($client);

        self::assertRouteSame('app_settings_account');
        self::assertSelectorTextContains('.alert-success', 'Your email address is now alice.new@example.test.');
        $user = $this->alice();
        self::assertSame('alice.new@example.test', $user->getEmail());
        self::assertNull($user->getPendingEmail());
    }

    public function testALinkForAnEarlierAddressOrForATakenAddressChangesNothing(): void
    {
        $client = $this->signedIn();
        $this->requestChange($client, 'first@example.test');
        $firstLink = $this->linkInMail('first@example.test');
        $this->requestChange($client, 'second@example.test');
        $secondLink = $this->linkInMail('second@example.test');

        $client->request(Request::METHOD_GET, $firstLink);
        $this->followAll($client);
        self::assertSelectorTextContains('.alert-danger', 'The link to verify your email appears to be for a different account or email.');

        UserFactory::createOne(['username' => 'bob', 'email' => 'second@example.test']);
        $client->request(Request::METHOD_GET, $secondLink);
        $this->followAll($client);
        self::assertRouteSame('app_settings_email');
        self::assertSelectorTextContains('.alert-danger', 'second@example.test now belongs to another account, so your address was not changed.');

        $user = $this->alice();
        self::assertSame('alice@example.test', $user->getEmail());
        self::assertSame('second@example.test', $user->getPendingEmail());
    }

    public function testAnAddressOfAnotherAccountIsRefusedWhenEntered(): void
    {
        $client = $this->signedIn();
        UserFactory::createOne(['username' => 'bob', 'email' => 'bob@example.test']);

        $this->requestChange($client, 'Bob@Example.test');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form[name="settings_email"]', 'This email address belongs to another account.');
        self::assertEmailCount(0);
        self::assertNull($this->alice()->getPendingEmail());
    }

    public function testTheChangeCanBeCancelled(): void
    {
        $client = $this->signedIn();
        $this->requestChange($client, 'alice.new@example.test');
        $link = $this->linkInMail('alice.new@example.test');
        $this->followAll($client);

        $client->submit($client->getCrawler()->selectButton('Cancel change')->form());
        $this->followAll($client);

        self::assertSelectorTextContains('.alert-success', 'The email change was cancelled.');
        self::assertSelectorNotExists('[data-testid="settings-email-pending"]');
        self::assertNull($this->alice()->getPendingEmail());

        $client->request(Request::METHOD_GET, $link);
        self::assertSame('alice@example.test', $this->alice()->getEmail(), 'the link of a cancelled change does nothing');
    }

    public function testTheLinkCanBeSentAgain(): void
    {
        $client = $this->signedIn();
        $this->requestChange($client, 'alice.new@example.test');
        $this->followAll($client);

        $client->submit($client->getCrawler()->selectButton('Send the link again')->form());

        self::assertCount(2, $this->mailsTo('alice.new@example.test'), 'a second link to the new address');
        self::assertCount(1, $this->mailsTo('alice@example.test'), 'no second notice to the current address');
        $this->linkInMail('alice.new@example.test');
        $this->followAll($client);
        self::assertSelectorTextContains('.alert-success', 'We sent the confirmation link to alice.new@example.test again.');
        self::assertSame('alice.new@example.test', $this->alice()->getPendingEmail());
    }

    public function testEnteringTheCurrentAddressChangesNothingOrCancelsTheChange(): void
    {
        $client = $this->signedIn();
        $this->requestChange($client, 'alice@example.test');
        $this->followAll($client);
        self::assertSelectorTextContains('.alert-info', 'This is already your email address.');

        $this->requestChange($client, 'alice.new@example.test');
        $this->followAll($client);
        $this->requestChange($client, 'alice@example.test');
        $this->followAll($client);

        self::assertSelectorTextContains('.alert-success', 'The email change was cancelled.');
        self::assertNull($this->alice()->getPendingEmail());
    }

    public function testSendingTheLinkAgainIsLimitedAndNeedsAPendingChange(): void
    {
        $client = $this->signedIn();
        $client->request(Request::METHOD_POST, '/settings/email/resend', ['_csrf_token' => 'wrong']);
        self::assertResponseStatusCodeSame(403);
        $client->request(Request::METHOD_POST, '/settings/email/cancel', ['_csrf_token' => 'wrong']);
        self::assertResponseStatusCodeSame(403);

        // The form and the resend share five requests per account (#2786), and the refused resend above was the first:
        // one change and three resends send mails, the fourth resend is refused.
        $this->requestChange($client, 'alice.new@example.test');
        $this->followAll($client);
        for ($i = 0; $i < 4; ++$i) {
            $client->submit($client->getCrawler()->selectButton('Send the link again')->form());
            $this->followAll($client);
        }
        self::assertSelectorTextContains('.alert-warning', 'Please wait before requesting another verification email.');
        self::assertCount(4, $this->mailsTo('alice.new@example.test'));

        $resend = $client->getCrawler()->selectButton('Send the link again')->form();
        $client->submit($client->getCrawler()->selectButton('Cancel change')->form());
        $this->followAll($client);
        $client->submit($resend);

        self::assertResponseRedirects('/settings/email');
        self::assertNull($this->alice()->getPendingEmail(), 'nothing to send without a pending change');
    }

    public function testTheFormSendsMailsFiveTimesIn15Minutes(): void
    {
        $client = $this->signedIn();
        for ($i = 1; $i <= 5; ++$i) {
            $this->requestChange($client, "alice.{$i}@example.test");
            $this->followAll($client);
        }

        $this->requestChange($client, 'alice.6@example.test');
        $this->followAll($client);

        self::assertSelectorTextContains('.alert-warning', 'Please wait before requesting another verification email.');
        self::assertCount(0, $this->mailsTo('alice.6@example.test'));
        self::assertSame('alice.5@example.test', $this->alice()->getPendingEmail(), 'a refused submit changes nothing');
    }

    public function testALinkForAnUnknownAccountIsNotFound(): void
    {
        $client = self::createClient();
        $client->request(Request::METHOD_GET, '/verify/email-change?id=999999');

        self::assertResponseStatusCodeSame(404);
    }

    private function signedIn(): KernelBrowser
    {
        $client = self::createClient();
        $client->followRedirects(false);
        $user = UserFactory::createOne(['username' => 'alice', 'email' => 'alice@example.test', 'isVerified' => true, 'locale' => 'en']);
        PasswordLogin::loginUser($client, $user);

        return $client;
    }

    private function signInWithForm(KernelBrowser $client, string $identifier): void
    {
        $client->submit($client->request(Request::METHOD_GET, '/login')->selectButton('Sign in')->form([
            'login[username]' => $identifier,
            'login[password]' => 'password',
        ]));
        $this->followAll($client);
    }

    private function followAll(KernelBrowser $client): void
    {
        while ($client->getResponse()->isRedirect()) {
            $client->followRedirect();
        }
    }

    private function requestChange(KernelBrowser $client, string $email): void
    {
        $client->submit($client->request(Request::METHOD_GET, '/settings/email')->selectButton('Save email')->form([
            'settings_email[email]' => $email,
        ]));
    }

    private function linkInMail(string $recipient): string
    {
        self::assertSame(1, preg_match('#href="(https?://[^"]*/verify/email-change\?[^"]*)"#', (string) $this->lastMailTo($recipient)->getHtmlBody(), $match));

        return html_entity_decode($match[1]);
    }

    /**
     * @return list<Email>
     */
    private function mailsTo(string $recipient): array
    {
        return array_values(array_filter(
            self::getMailerMessages(),
            static fn (object $message): bool => $message instanceof Email && \in_array($recipient, array_map(static fn (Address $address): string => $address->getAddress(), $message->getTo()), true),
        ));
    }

    private function lastMailTo(string $recipient): Email
    {
        $mails = $this->mailsTo($recipient);
        self::assertNotSame([], $mails, sprintf('no mail to %s', $recipient));
        $mail = end($mails);
        self::assertInstanceOf(Email::class, $mail);

        return $mail;
    }

    private function alice(): User
    {
        $user = UserFactory::find(['username' => 'alice']);
        refresh($user);

        return $user;
    }
}
