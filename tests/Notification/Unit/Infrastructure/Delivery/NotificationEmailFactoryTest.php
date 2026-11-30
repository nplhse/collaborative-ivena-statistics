<?php

declare(strict_types=1);

namespace App\Tests\Notification\Unit\Infrastructure\Delivery;

use App\Notification\Application\Inbox\InboxEntry;
use App\Notification\Infrastructure\Delivery\NotificationEmailFactory;
use App\Shared\Application\Locale\LocaleResolver;
use App\Shared\Infrastructure\Locale\LocaleCookieManager;
use App\Shared\Infrastructure\Mail\MailConfig;
use App\Tests\Notification\Doubles\EchoTranslator;
use App\Tests\Notification\Doubles\NotificationRoutes;
use App\Tests\Notification\Doubles\SubjectPrefixingEmailCustomizer;
use App\Tests\Support\Notification\InboxEntries;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Texts come from EchoTranslator ("domain:key {parameters}"), links from a generator over three routes on
 * http://localhost.
 */
final class NotificationEmailFactoryTest extends TestCase
{
    public function testTheGenericEmailCarriesTitleMessageAndLinks(): void
    {
        $email = $this->factory()->create(7, 'test.email', InboxEntries::entry(1, route: 'app_import_index'), new User());

        self::assertSame([
            'title' => 'notification:test.example.title {"name":"Klinikum"}',
            'message' => 'notification:test.example.message {"name":"Klinikum"}',
            'actionUrl' => 'http://localhost/import',
            'inboxUrl' => 'http://localhost/notifications',
        ], $email->getContext());
    }

    public function testTheSubjectIsTheTitleAndTheTemplateTheGenericOne(): void
    {
        $email = $this->factory()->create(7, 'test.email', InboxEntries::entry(1), new User());

        self::assertSame(
            ['notification:test.example.title {"name":"Klinikum"}', NotificationEmailFactory::DEFAULT_TEMPLATE],
            [$email->getSubject(), $email->getHtmlTemplate()],
        );
    }

    public function testTheDeliveryIdTravelsInAHeader(): void
    {
        $email = $this->factory()->create(7, 'test.email', InboxEntries::entry(1), new User());

        self::assertSame('7', $email->getHeaders()->get(NotificationEmailFactory::DELIVERY_ID_HEADER)?->getBodyAsString());
    }

    public function testSenderAndReplyToComeFromTheMailConfig(): void
    {
        $email = $this->factory()->create(7, 'test.email', InboxEntries::entry(1), new User());

        self::assertSame(
            ['no-reply@example.test', 'Test App', 'support@example.test'],
            [$email->getFrom()[0]->getAddress(), $email->getFrom()[0]->getName(), $email->getReplyTo()[0]->getAddress()],
        );
    }

    public function testWithoutAReplyToAddressNoneIsSet(): void
    {
        $email = $this->factory(replyTo: '')->create(7, 'test.email', InboxEntries::entry(1), new User());

        self::assertSame([], $email->getReplyTo());
    }

    #[DataProvider('entriesWithoutLink')]
    public function testEntriesWithoutUsableRouteGetNoLink(InboxEntry $entry): void
    {
        $email = $this->factory()->create(7, 'test.email', $entry, new User());

        self::assertNull($email->getContext()['actionUrl']);
    }

    /**
     * @return iterable<string, array{InboxEntry}>
     */
    public static function entriesWithoutLink(): iterable
    {
        yield 'no route' => [InboxEntries::entry(1)];
        yield 'unknown route' => [InboxEntries::entry(1, route: 'app_does_not_exist')];
        yield 'missing route parameter' => [InboxEntries::entry(1, route: 'app_notification_open')];
    }

    #[DataProvider('locales')]
    public function testTheEmailIsInTheRecipientsLocale(?string $userLocale, string $expected): void
    {
        $email = $this->factory()->create(7, 'test.email', InboxEntries::entry(1), new User()->setLocale($userLocale));

        self::assertSame($expected, $email->getLocale());
    }

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function locales(): iterable
    {
        yield 'explicit German' => ['de', 'de'];
        yield 'no locale chosen' => [null, 'en'];
    }

    public function testACustomizerOfTheTypeTakesOverSubjectTemplateAndHeaders(): void
    {
        $factory = $this->factory(customizers: [new SubjectPrefixingEmailCustomizer('test.custom')]);

        $email = $factory->create(7, 'test.custom', InboxEntries::entry(1), new User());

        self::assertSame(
            ['Custom: notification:test.example.title {"name":"Klinikum"}', '@Test/custom.html.twig', 'yes'],
            [$email->getSubject(), $email->getHtmlTemplate(), $email->getHeaders()->get('X-Custom')?->getBodyAsString()],
        );
    }

    public function testACustomizerOfAnotherTypeChangesNothing(): void
    {
        $factory = $this->factory(customizers: [new SubjectPrefixingEmailCustomizer('test.custom')]);

        $email = $factory->create(7, 'test.email', InboxEntries::entry(1), new User());

        self::assertSame(NotificationEmailFactory::DEFAULT_TEMPLATE, $email->getHtmlTemplate());
    }

    /**
     * @param list<SubjectPrefixingEmailCustomizer> $customizers
     */
    private function factory(string $replyTo = 'support@example.test', array $customizers = []): NotificationEmailFactory
    {
        return new NotificationEmailFactory(
            new EchoTranslator(),
            NotificationRoutes::urlGenerator(),
            new MailConfig('no-reply@example.test', 'Test App', 'Test App', $replyTo),
            new LocaleResolver(new LocaleCookieManager(new MockClock('2026-10-22 12:00:00'))),
            $customizers,
        );
    }
}
