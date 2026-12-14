<?php

declare(strict_types=1);

namespace App\Tests\Notification\Functional\Controller;

use App\Notification\Domain\Entity\Notification;
use App\Notification\Domain\Enum\NotificationAccessScope;
use App\Notification\Domain\Enum\NotificationPriority;
use App\Notification\Infrastructure\Factory\NotificationFactory;
use App\Notification\Infrastructure\Factory\NotificationRecipientStateFactory;
use App\Tests\Support\Foundry\DatabaseWebTestCase;
use App\Tests\Support\RateLimit\DeniesRateLimiter;
use App\Tests\Support\Security\InteractsWithAuthenticatedUser;
use App\User\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Wiring of the poll endpoint: answer codes, the JSON shape, the visible-toast limit and the real texts.
 * Claiming is checked in DbalNotificationToastClaimerTest, visibility in NotificationViewFactoryTest and
 * grouping in NotificationToastGrouperTest. The clock stands at 2026-10-22 12:00:00; toasts are pending until 12:05.
 */
final class NotificationPollControllerTest extends DatabaseWebTestCase
{
    use ClockSensitiveTrait;
    use DeniesRateLimiter;
    use InteractsWithAuthenticatedUser;

    public function testAnonymousVisitorsAreSentToLogin(): void
    {
        $client = self::createClient();

        $client->request(Request::METHOD_GET, '/notifications/poll');

        self::assertResponseRedirects();
    }

    public function testAnswersNoContentWhenNothingChanged(): void
    {
        $client = self::createClient();
        $user = $this->loginAsRoleUser($client);
        NotificationRecipientStateFactory::createOne(['user' => $user, 'version' => 4, 'unreadCount' => 1]);

        $client->request(Request::METHOD_GET, '/notifications/poll?version=4');

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
    }

    public function testAChangedVersionUpdatesTheBadgeWithoutBeingTracked(): void
    {
        $client = self::createClient();
        $user = $this->loginAsRoleUser($client);
        NotificationRecipientStateFactory::createOne(['user' => $user, 'version' => 5, 'unreadCount' => 2]);

        $data = $this->poll($client, 4);

        self::assertSame(
            ['version' => 5, 'unreadCount' => 2, 'badgeLabel' => 'Notifications, 2 unread', 'toasts' => [], 'more' => null],
            $data,
        );
        self::assertSame(0, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM analytics_request WHERE route_name = 'app_notification_poll'"), 'polls are not tracked as page views');
    }

    public function testAPendingToastIsHandedOutEvenWithAnEqualVersion(): void
    {
        $client = self::createClient();
        $user = $this->loginAsRoleUser($client);
        NotificationRecipientStateFactory::createOne(['user' => $user, 'version' => 3, 'unreadCount' => 1]);
        $notification = $this->pendingToast($user, [
            'priority' => NotificationPriority::High,
            'titleKey' => 'import.failed.title',
            'messageKey' => 'import.failed.message',
            'parameters' => ['importName' => 'Januar', 'hospitalName' => 'Klinikum Test', 'reason' => 'no_rows'],
            'actionRoute' => 'app_notification_index',
        ]);

        $data = $this->poll($client, 3);

        self::assertSame([[
            'id' => $notification->getId(),
            'title' => 'Import "Januar" failed',
            'message' => 'Klinikum Test: The file contains no rows.',
            'url' => '/notifications/'.$notification->getId().'/open',
            'severity' => 'warning',
            'important' => true,
        ]], $data['toasts']);
    }

    public function testShowsThreeToastsAndSummarizesTheRest(): void
    {
        $client = self::createClient();
        $user = $this->loginAsRoleUser($client);
        NotificationRecipientStateFactory::createOne(['user' => $user, 'version' => 1]);
        foreach (range(1, 5) as $ignored) {
            $this->pendingToast($user, ['priority' => NotificationPriority::Low]);
        }

        $data = $this->poll($client, 1);

        self::assertCount(3, $data['toasts']);
        self::assertSame(['label' => '2 more notifications', 'url' => '/notifications?filter=unread'], $data['more']);
    }

    public function testHiddenToastsAreClaimedButNotShown(): void
    {
        $client = self::createClient();
        $user = $this->loginAsRoleUser($client);
        NotificationRecipientStateFactory::createOne(['user' => $user, 'version' => 1]);
        $this->pendingToast($user, ['accessScope' => NotificationAccessScope::Role, 'requiredRole' => 'ROLE_ADMIN']);

        $data = $this->poll($client, 1);

        self::assertSame([], $data['toasts']);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM notification WHERE toast_claimed_at IS NULL'));
    }

    public function testImportToastsOfOnePollAreCollapsedIntoOneToast(): void
    {
        $client = self::createClient();
        $user = $this->loginAsRoleUser($client);
        NotificationRecipientStateFactory::createOne(['user' => $user, 'version' => 1]);
        $this->importToast($user, 'import.completed', 'Januar', NotificationPriority::Normal);
        $this->importToast($user, 'import.completed', 'Februar', NotificationPriority::Normal);
        $this->importToast($user, 'import.failed', 'März', NotificationPriority::High);

        $data = $this->poll($client, 1);

        self::assertSame([[
            'id' => null,
            'title' => '3 imports processed, 1 failed',
            'message' => 'See the import list and your notifications for each result.',
            'url' => '/import',
            'severity' => 'warning',
            'important' => true,
        ]], $data['toasts']);
    }

    public function testRejectsPollsBeyondTheRateLimit(): void
    {
        $client = self::createClient();
        $user = $this->loginAsRoleUser($client);
        $this->denyRateLimiter('limiter.notification_poll', 'notification_poll_'.$user->getId());

        $client->request(Request::METHOD_GET, '/notifications/poll?version=0');

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        self::assertGreaterThan(0, (int) $client->getResponse()->headers->get('Retry-After'));
    }

    /**
     * @return array<string, mixed>
     */
    private function poll(KernelBrowser $client, int $version): array
    {
        self::mockTime('2026-10-22 12:00:00');
        $client->request(Request::METHOD_GET, '/notifications/poll?version='.$version);
        self::assertResponseIsSuccessful();
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));

        $data = json_decode((string) $client->getResponse()->getContent(), true, 8, \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        /* @var array<string, mixed> $data */
        return $data;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function pendingToast(User $user, array $attributes = []): Notification
    {
        return NotificationFactory::createOne([
            'recipient' => $user,
            'createdAt' => new \DateTimeImmutable('2026-10-22 11:59:00'),
            'toastPendingUntil' => new \DateTimeImmutable('2026-10-22 12:05:00'),
            ...$attributes,
        ]);
    }

    private function importToast(User $user, string $type, string $importName, NotificationPriority $priority): Notification
    {
        return $this->pendingToast($user, [
            'type' => $type,
            'priority' => $priority,
            'titleKey' => $type.'.title',
            'messageKey' => $type.'.message',
            'parameters' => ['importName' => $importName, 'hospitalName' => 'Klinikum Test', 'rowsTotal' => 5, 'rowsOk' => 5, 'rowsRejected' => 0, 'reason' => 'no_rows'],
        ]);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
