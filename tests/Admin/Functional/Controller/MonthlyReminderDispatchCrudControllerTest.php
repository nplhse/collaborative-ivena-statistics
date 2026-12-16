<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Engagement\Application\Dto\MonthlyReminderTrigger;
use App\Engagement\Domain\Entity\MonthlyReminderDispatch;
use App\Engagement\Domain\Enum\MonthlyReminderDispatchStatus;
use App\User\Application\AccountRemoval\AccountRemovalTrigger;
use App\User\Domain\Factory\UserFactory;
use App\User\Infrastructure\AccountRemoval\AccountRemover;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class MonthlyReminderDispatchCrudControllerTest extends WebTestCase
{
    use Factories;
    use MailerAssertionsTrait;

    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'reminder-admin']));
    }

    public function testAdminCanViewReadOnlyReminderDispatchList(): void
    {
        $this->dispatch(HospitalFactory::createOne(), '2026-06', MonthlyReminderTrigger::Scheduler, MonthlyReminderDispatchStatus::Sent, null, '2026-07-01 08:05');

        $this->client->request(Request::METHOD_GET, '/admin/monthly-reminder-dispatch');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('tbody', '2026-06');
    }

    public function testReminderDispatchIndexOmitsSecondaryColumns(): void
    {
        $this->dispatch(HospitalFactory::createOne(), '2026-07', MonthlyReminderTrigger::Admin, MonthlyReminderDispatchStatus::Sent, null, '2026-07-01 08:05');

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/monthly-reminder-dispatch');

        self::assertResponseIsSuccessful();
        $headers = $crawler->filter('table thead th')->each(static fn (Crawler $node): string => trim($node->text()));
        self::assertSame(
            ['Hospital', 'Reporting period', 'Trigger', 'Status', 'Queued at'],
            array_values(array_intersect(['Hospital', 'Reporting period', 'Trigger', 'Status', 'Queued at', 'Recipient', 'Delivered at'], $headers)),
        );
    }

    public function testReminderDispatchDetailShowsRecipientAndDelivery(): void
    {
        $hospital = $this->hospitalWithOwner();
        $dispatch = $this->dispatch($hospital, '2026-08', MonthlyReminderTrigger::Cli, MonthlyReminderDispatchStatus::Sent, $hospital->getOwner()?->getId(), '2026-08-01 09:10');

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/monthly-reminder-dispatch/'.$dispatch->getId());

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Recipient', $crawler->text());
        // The dispatch keeps the account (ADR 052, section 10); the detail shows its current username.
        self::assertStringContainsString('erin-owner', $crawler->text());
        self::assertStringContainsString('Delivered at', $crawler->text());
    }

    public function testReminderDispatchDetailShowsMarkupInTheRecipientNameAsText(): void
    {
        // The username pattern rules out markup today (UserUsernameConstraints); the detail must not rely on it (#2511).
        $owner = UserFactory::createOne(['username' => '<b>bold-owner</b>']);
        $dispatch = $this->dispatch(HospitalFactory::createOne(), '2026-08', MonthlyReminderTrigger::Cli, MonthlyReminderDispatchStatus::Sent, $owner->getId(), '2026-08-01 09:10');

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/monthly-reminder-dispatch/'.$dispatch->getId());

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('<b>bold-owner</b>', $crawler->text());
        self::assertStringContainsString('&lt;b&gt;bold-owner&lt;/b&gt;', (string) $this->client->getResponse()->getContent());
    }

    public function testReminderDispatchDetailShowsARemovedOrMissingRecipientWithoutAName(): void
    {
        $admin = UserFactory::new()->asAdmin()->create(['username' => 'remover']);
        $former = UserFactory::createOne(['username' => 'former-owner']);
        self::getContainer()->get(AccountRemover::class)->remove($former, AccountRemovalTrigger::Admin, $admin);
        $removed = $this->dispatch(HospitalFactory::createOne(), '2026-08', MonthlyReminderTrigger::Cli, MonthlyReminderDispatchStatus::Sent, $former->getId(), '2026-08-01 09:10');
        $missing = $this->dispatch(HospitalFactory::createOne(), '2026-07', MonthlyReminderTrigger::Cli, MonthlyReminderDispatchStatus::Sent, null, '2026-07-01 09:10');

        $removedText = $this->client->request(Request::METHOD_GET, '/admin/monthly-reminder-dispatch/'.$removed->getId())->text();
        self::assertStringContainsString('Deleted user #'.$former->getId(), $removedText);
        self::assertStringNotContainsString('former-owner', $removedText);

        $this->client->request(Request::METHOD_GET, '/admin/monthly-reminder-dispatch/'.$missing->getId());
        self::assertResponseIsSuccessful();
    }

    public function testTheResendActionCarriesARequestIdAndNamesHospitalAndOwner(): void
    {
        $hospital = $this->hospitalWithOwner();
        $dispatch = $this->dispatch($hospital, '2026-08', MonthlyReminderTrigger::Cli, MonthlyReminderDispatchStatus::Sent, $hospital->getOwner()?->getId(), '2026-08-01 09:10');

        $detail = $this->client->request(Request::METHOD_GET, '/admin/monthly-reminder-dispatch/'.$dispatch->getId());

        self::assertMatchesRegularExpression('/requestId=[0-9a-f-]{36}/', $this->sendReminderUrl($dispatch));
        self::assertSame(
            'Send the data import reminder for Klinikum Confirm to Dr. Erin Owner now?',
            $detail->filter('button.action-sendMonthlyReminder')->first()->attr('data-action-confirmation-message'),
        );
    }

    public function testReminderDispatchSendActionQueuesEmailForHospitalOwner(): void
    {
        $owner = UserFactory::createOne(['email' => 'dispatch-owner@example.test', 'isVerified' => true]);
        $hospital = HospitalFactory::createOne([
            'owner' => $owner,
            'isParticipating' => true,
        ]);
        $dispatch = $this->dispatch($hospital, '2026-05', MonthlyReminderTrigger::Scheduler, MonthlyReminderDispatchStatus::Failed, $owner->getId(), null, 'SMTP unavailable');

        $link = $this->sendReminderUrl($dispatch);

        // #2507: a GET, for example from a link on another page, and an invalid token send nothing.
        $this->client->request(Request::METHOD_GET, $link);
        // The POST-only route does not match; depending on the path the CMS page route answers 404 instead of 405.
        self::assertTrue($this->client->getResponse()->isClientError());
        self::assertEmailCount(0);

        $this->client->request(Request::METHOD_POST, (string) preg_replace('/token=[^&]+/', 'token=invalid', $link));
        self::assertResponseRedirects();
        self::assertStringContainsString('The reminder was not sent', $this->client->followRedirect()->filter('body')->text());
        self::assertEmailCount(0);

        $this->client->request(Request::METHOD_POST, $link);

        self::assertResponseRedirects();
        self::assertEmailCount(1);
        self::assertEmailAddressContains(self::getMailerMessage() ?? throw new \LogicException('No mail sent.'), 'To', 'dispatch-owner@example.test');

        // A newly rendered action has a new request id, so only the sender's lock window refuses it.
        $this->client->request(Request::METHOD_POST, $this->sendReminderUrl($dispatch));
        // The mailer assertions see the mails of all requests of the client (Symfony 8.2): still only the first one.
        self::assertEmailCount(1);
        self::assertStringContainsString('A reminder was sent recently.', $this->client->followRedirect()->filter('body')->text());
    }

    /** The URL the send-reminder form of the dispatch detail page posts to. */
    private function sendReminderUrl(MonthlyReminderDispatch $dispatch): string
    {
        return (string) $this->client->request(Request::METHOD_GET, '/admin/monthly-reminder-dispatch/'.$dispatch->getId())
            ->filter('form.action-sendMonthlyReminder')->first()->attr('action');
    }

    public function testCreateActionIsDisabled(): void
    {
        $this->client->request(Request::METHOD_GET, '/admin/monthly-reminder-dispatch/new');

        self::assertResponseStatusCodeSame(403);
    }

    private function hospitalWithOwner(): Hospital
    {
        return HospitalFactory::createOne([
            'name' => 'Klinikum Confirm',
            'owner' => UserFactory::createOne(['username' => 'erin-owner', 'displayName' => 'Dr. Erin Owner']),
        ]);
    }

    private function dispatch(
        Hospital $hospital,
        string $period,
        MonthlyReminderTrigger $trigger,
        MonthlyReminderDispatchStatus $status,
        ?int $recipient,
        ?string $deliveredAt,
        ?string $error = null,
    ): MonthlyReminderDispatch {
        $dispatch = new MonthlyReminderDispatch(
            $hospital,
            $period,
            $trigger->value,
            new \DateTimeImmutable($period.'-01 08:00:00'),
            $status,
            $recipient,
            $error,
            null === $deliveredAt ? null : new \DateTimeImmutable($deliveredAt),
        );
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($dispatch);
        $entityManager->flush();

        return $dispatch;
    }
}
