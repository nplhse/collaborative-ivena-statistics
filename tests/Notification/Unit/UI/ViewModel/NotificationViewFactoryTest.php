<?php

declare(strict_types=1);

namespace App\Tests\Notification\Unit\UI\ViewModel;

use App\Notification\Application\Definition\NotificationRegistry;
use App\Notification\Application\Inbox\InboxEntry;
use App\Notification\Application\Inbox\NotificationVisibilityResolver;
use App\Notification\Domain\Enum\NotificationAccessScope;
use App\Notification\UI\ViewModel\NotificationView;
use App\Notification\UI\ViewModel\NotificationViewFactory;
use App\Tests\Notification\Doubles\NotificationRoutes;
use App\Tests\Notification\Doubles\RecordingHospitalAccess;
use App\Tests\Support\Notification\InboxEntries;
use App\Tests\Support\Notification\Type\LocalizedTestNotification;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Translation\IdentityTranslator;

/**
 * The viewer may see hospital 10 but not hospital 20 and holds no role. The request locale is German; only the type
 * test.localized changes its parameters for display, the entries of other tests have an unregistered type.
 */
final class NotificationViewFactoryTest extends TestCase
{
    public function testVisibleEntryKeepsItsTexts(): void
    {
        $entry = InboxEntries::entry(1, readAt: new \DateTimeImmutable('2026-10-22 13:00:00'));

        $view = $this->buildOne($entry);

        self::assertSame(
            ['notification', 'test.example.title', 'test.example.message', ['name' => 'Klinikum'], true, false],
            [$view->translationDomain, $view->titleKey, $view->messageKey, $view->parameters, $view->isRead, $view->isRedacted],
        );
    }

    public function testVisibleEntryGetsTheParametersOfItsTypeInTheRequestLocale(): void
    {
        $view = $this->buildOne(InboxEntries::entry(1, type: 'test.localized'));

        self::assertSame(['name' => 'Klinikum', 'locale' => 'de'], $view->parameters);
    }

    public function testRedactedEntryKeepsNoParameters(): void
    {
        $view = $this->buildOne(InboxEntries::entry(4, NotificationAccessScope::Hospital, hospitalId: 20, type: 'test.localized'));

        self::assertSame([], $view->parameters);
    }

    #[DataProvider('links')]
    public function testVisibleEntryHasALinkOnlyWithAUsableRoute(InboxEntry $entry, bool $hasLink): void
    {
        $view = $this->buildOne($entry);

        self::assertSame($hasLink, $view->hasLink);
    }

    /**
     * @return iterable<string, array{InboxEntry, bool}>
     */
    public static function links(): iterable
    {
        yield 'route' => [InboxEntries::entry(1, route: 'app_notification_index'), true];
        yield 'route with its parameter' => [InboxEntries::entry(1, route: 'app_notification_open', actionParameters: ['id' => 5]), true];
        yield 'no route' => [InboxEntries::entry(1), false];
        yield 'unknown route' => [InboxEntries::entry(1, route: 'app_route_that_does_not_exist'), false];
        yield 'missing route parameter' => [InboxEntries::entry(1, route: 'app_notification_open'), false];
    }

    public function testEntryOfAHospitalWithoutAccessIsRedacted(): void
    {
        $entry = InboxEntries::entry(4, NotificationAccessScope::Hospital, hospitalId: 20, route: 'app_notification_index');

        $view = $this->buildOne($entry);

        self::assertSame(
            [NotificationViewFactory::REDACTED_DOMAIN, NotificationViewFactory::REDACTED_TITLE_KEY, NotificationViewFactory::REDACTED_MESSAGE_KEY, [], false, true],
            [$view->translationDomain, $view->titleKey, $view->messageKey, $view->parameters, $view->hasLink, $view->isRedacted],
        );
    }

    public function testHiddenEntriesAreLeftOut(): void
    {
        $entries = [InboxEntries::entry(1), InboxEntries::entry(2, NotificationAccessScope::Role, role: 'ROLE_ADMIN'), InboxEntries::entry(3)];

        $views = $this->factory()->build(new User(), $entries);

        self::assertSame([1, 3], array_map(static fn (NotificationView $view): int => $view->id, $views));
    }

    #[DataProvider('targets')]
    public function testTargetUrlOnlyForVisibleEntriesWithARoute(InboxEntry $entry, ?string $expected): void
    {
        $url = $this->factory()->targetUrl(new User(), $entry);

        self::assertSame($expected, $url);
    }

    /**
     * @return iterable<string, array{InboxEntry, ?string}>
     */
    public static function targets(): iterable
    {
        yield 'visible' => [InboxEntries::entry(1, NotificationAccessScope::Hospital, hospitalId: 10, route: 'app_notification_index'), '/notifications'];
        yield 'redacted' => [InboxEntries::entry(2, NotificationAccessScope::Hospital, hospitalId: 20, route: 'app_notification_index'), null];
        yield 'hidden' => [InboxEntries::entry(3, NotificationAccessScope::Role, role: 'ROLE_ADMIN', route: 'app_notification_index'), null];
        yield 'without route' => [InboxEntries::entry(4), null];
    }

    private function buildOne(InboxEntry $entry): NotificationView
    {
        $views = $this->factory()->build(new User(), [$entry]);
        self::assertCount(1, $views);

        return $views[0];
    }

    private function factory(): NotificationViewFactory
    {
        $translator = new IdentityTranslator();
        $translator->setLocale('de');

        return new NotificationViewFactory(
            new NotificationVisibilityResolver(new RecordingHospitalAccess([10]), new RoleHierarchy([])),
            NotificationRoutes::urlGenerator(),
            new NotificationRegistry(['test.localized' => LocalizedTestNotification::class]),
            $translator,
        );
    }
}
