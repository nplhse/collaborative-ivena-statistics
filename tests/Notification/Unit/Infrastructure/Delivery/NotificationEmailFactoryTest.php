<?php

declare(strict_types=1);

namespace App\Tests\Notification\Unit\Infrastructure\Delivery;

use App\Allocation\Infrastructure\Notification\HospitalAssignmentDecidedNotification;
use App\Notification\Application\Contract\NotificationEmailCustomizerInterface;
use App\Notification\Application\Definition\NotificationRegistry;
use App\Notification\Application\Delivery\NotificationEmailContent;
use App\Notification\Application\Inbox\InboxEntry;
use App\Notification\Infrastructure\Delivery\NotificationEmailFactory;
use App\Notification\Infrastructure\Delivery\NotificationEmailFooter;
use App\Notification\Infrastructure\Query\NotificationSubjectResolver;
use App\Shared\Application\Locale\LocaleResolver;
use App\Shared\Infrastructure\Locale\LocaleCookieManager;
use App\Shared\Infrastructure\Mail\MailConfig;
use App\Tests\Notification\Doubles\EchoTranslator;
use App\Tests\Notification\Doubles\NotificationRoutes;
use App\Tests\Notification\Doubles\SubjectPrefixingEmailCustomizer;
use App\Tests\Support\Notification\InboxEntries;
use App\Tests\Support\Notification\Type\EmailOnlyTestNotification;
use App\Tests\Support\Notification\Type\EmailTestNotification;
use App\Tests\Support\Notification\Type\LocalizedTestNotification;
use App\Tests\Support\Notification\Type\RoleEmailTestNotification;
use App\User\Domain\Entity\User;
use App\User\Infrastructure\Notification\AccountLockedNotification;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Texts come from EchoTranslator ("domain:key {parameters}"), links from a generator over a few routes on
 * http://localhost.
 */
final class NotificationEmailFactoryTest extends TestCase
{
    public function testTheGenericEmailCarriesTitleMessageAndLinks(): void
    {
        $email = $this->factory()->create(7, 'test.email', InboxEntries::entry(1, route: 'app_import_index'), new User()->setUsername('jdoe'));

        $context = $email->getContext();
        unset($context['emailFooter']);
        self::assertSame([
            'greetingName' => 'jdoe',
            'title' => 'notification:test.example.title {"name":"Klinikum"}',
            'message' => 'notification:test.example.message {"name":"Klinikum"}',
            'actionUrl' => 'http://localhost/import',
        ], $context);
    }

    public function testAnEmailTheUserCanSwitchOffSaysWhyAndLinksToItsSetting(): void
    {
        $email = $this->factory()->create(7, 'test.email', InboxEntries::entry(1), new User());

        self::assertSame([
            'text' => 'notification:notification.email.footer.reason {"app":"Test App","label":"notification:test.email.label []"}',
            'settingsUrl' => 'http://localhost/settings/notifications?type=test.email#notification-type-test.email',
        ], $email->getContext()['emailFooter']);
    }

    public function testRoleScopedTypesGetTheSameFooter(): void
    {
        $email = $this->factory()->create(7, 'test.role_email', InboxEntries::entry(1), new User());

        self::assertSame(
            'http://localhost/settings/notifications?type=test.role_email#notification-type-test.role_email',
            $email->getContext()['emailFooter']['settingsUrl'],
        );
    }

    public function testAnEmailTheUserCannotSwitchOffHasNoSettingsLink(): void
    {
        $email = $this->factory()->create(7, 'security.account_locked', InboxEntries::entry(1), new User());

        self::assertSame([
            'text' => 'notification:notification.email.footer.account {"app":"Test App"}',
            'settingsUrl' => null,
        ], $email->getContext()['emailFooter']);
    }

    public function testTheEmailTextsOfTheTypeReplaceTheInboxTextsAndTheTypeSetsTheTone(): void
    {
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', [
            'test.example.title' => 'Request for {name} approved',
            'test.example.message' => 'Inbox message',
            'hospital_assignment.decided.email.heading' => 'Approved',
            'hospital_assignment.decided.email.message' => 'An administrator approved your request:',
            'hospital_assignment.decided.email.highlight_label' => 'Hospital',
            'hospital_assignment.decided.email.highlight' => '{name}',
            'hospital_assignment.decided.email.highlight_details' => 'since today',
            'hospital_assignment.decided.email.note' => 'My hospitals shows it.',
            'hospital_assignment.decided.email.action' => 'Open my hospitals',
        ], 'en', 'notification+intl-icu');

        $entry = InboxEntries::entry(1);
        $entry = $entry->withParameters(['name' => 'Klinikum', 'decision' => 'approved']);
        $email = $this->factory(translator: $translator)->create(7, 'hospital_assignment.decided', $entry, new User());

        $context = $email->getContext();
        self::assertSame('Request for Klinikum approved', $email->getSubject(), 'the subject stays the title');
        self::assertSame([
            'message' => 'An administrator approved your request:',
            'emailTone' => 'success',
            'heading' => 'Approved',
            'note' => 'My hospitals shows it.',
            'actionLabel' => 'Open my hospitals',
            'highlight' => ['label' => 'Hospital', 'value' => 'Klinikum', 'details' => 'since today'],
        ], array_intersect_key($context, array_flip(['message', 'emailTone', 'heading', 'note', 'actionLabel', 'highlight'])));
    }

    public function testWithoutEmailTextsTheGenericEmailKeepsTheInboxTextsAndHasNoTone(): void
    {
        $context = $this->factory()->create(7, 'test.email', InboxEntries::entry(1), new User())->getContext();

        self::assertSame(
            ['notification:test.example.message {"name":"Klinikum"}', false, false, false, false, false],
            [$context['message'], isset($context['emailTone']), isset($context['heading']), isset($context['note']), isset($context['actionLabel']), isset($context['highlight'])],
        );
    }

    public function testATypeThatIsNoLongerDeclaredStillGetsANeutralFooter(): void
    {
        $email = $this->factory()->create(7, 'test.removed', InboxEntries::entry(1), new User());

        self::assertSame([
            'text' => 'notification:notification.email.footer.generic {"app":"Test App"}',
            'settingsUrl' => null,
        ], $email->getContext()['emailFooter']);
    }

    public function testACustomizerThatReplacesTheContextKeepsGreetingAndFooter(): void
    {
        $factory = $this->factory(customizers: [new SubjectPrefixingEmailCustomizer('test.email_only')]);

        $email = $factory->create(7, 'test.email_only', InboxEntries::entry(1), new User()->setUsername('jdoe'));

        $context = $email->getContext();
        self::assertSame(
            [true, 'jdoe', 'http://localhost/settings/notifications?type=test.email_only#notification-type-test.email_only'],
            [$context['custom'] ?? null, $context['greetingName'] ?? null, $context['emailFooter']['settingsUrl'] ?? null],
        );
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
        $factory = $this->factory(customizers: [new SubjectPrefixingEmailCustomizer('test.email_only')]);

        $email = $factory->create(7, 'test.email_only', InboxEntries::entry(1), new User());

        self::assertSame(
            ['Custom: notification:test.example.title {"name":"Klinikum"}', '@Test/custom.html.twig', 'yes'],
            [$email->getSubject(), $email->getHtmlTemplate(), $email->getHeaders()->get('X-Custom')?->getBodyAsString()],
        );
    }

    public function testTextsAndCustomizersGetTheParametersOfTheTypeInTheRecipientsLocale(): void
    {
        $customizer = new class implements NotificationEmailCustomizerInterface {
            /** @var array<string, scalar|null> */
            public array $parameters = [];

            #[\Override]
            public function supports(string $type): bool
            {
                return true;
            }

            #[\Override]
            public function customize(NotificationEmailContent $content, User $recipient): void
            {
                $this->parameters = $content->parameters;
            }
        };

        $email = $this->factory(customizers: [$customizer])->create(7, 'test.localized', InboxEntries::entry(1, type: 'test.localized'), new User()->setLocale('de'));

        self::assertSame(
            ['notification:test.example.title {"name":"Klinikum","locale":"de"}', ['name' => 'Klinikum', 'locale' => 'de'], 'info'],
            [$email->getSubject(), $customizer->parameters, $email->getContext()['emailTone'] ?? null],
            'the tone is decided from the stored parameters',
        );
    }

    public function testACustomizerOfAnotherTypeChangesNothing(): void
    {
        $factory = $this->factory(customizers: [new SubjectPrefixingEmailCustomizer('test.email_only')]);

        $email = $factory->create(7, 'test.email', InboxEntries::entry(1), new User());

        self::assertSame(NotificationEmailFactory::DEFAULT_TEMPLATE, $email->getHtmlTemplate());
    }

    /**
     * @param list<NotificationEmailCustomizerInterface> $customizers
     */
    private function factory(string $replyTo = 'support@example.test', array $customizers = [], ?TranslatorInterface $translator = null): NotificationEmailFactory
    {
        $translator ??= new EchoTranslator();
        $mailConfig = new MailConfig('no-reply@example.test', 'Test App', 'Test App', $replyTo);
        $registry = new NotificationRegistry([
            'test.email' => EmailTestNotification::class,
            'test.email_only' => EmailOnlyTestNotification::class,
            'test.role_email' => RoleEmailTestNotification::class,
            'security.account_locked' => AccountLockedNotification::class,
            'hospital_assignment.decided' => HospitalAssignmentDecidedNotification::class,
            'test.localized' => LocalizedTestNotification::class,
        ]);

        return new NotificationEmailFactory(
            $translator,
            NotificationRoutes::urlGenerator(),
            $mailConfig,
            new LocaleResolver(new LocaleCookieManager(new MockClock('2026-10-22 12:00:00'))),
            $registry,
            $customizers,
            new NotificationEmailFooter($translator, NotificationRoutes::urlGenerator(), $mailConfig, $registry),
            // The entries of these tests name no account, so the resolver never queries.
            new NotificationSubjectResolver($this->createStub(Connection::class), $translator),
        );
    }
}
