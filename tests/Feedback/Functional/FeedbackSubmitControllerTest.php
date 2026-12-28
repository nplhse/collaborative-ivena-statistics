<?php

declare(strict_types=1);

namespace App\Tests\Feedback\Functional;

use App\Feedback\Application\FeedbackMessageFingerprint;
use App\Feedback\Domain\Entity\Feedback;
use App\Feedback\Domain\Enum\FeedbackCategory;
use App\Feedback\Infrastructure\Repository\FeedbackRepository;
use App\Kernel;
use App\Shared\Application\Privacy\KeyedHash;
use App\Tests\Support\Browser\CookieConsentTestHelper;
use App\Tests\Support\RateLimit\DeniesRateLimiter;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Now is 2026-11-29 10:00:00; the widget was rendered ten seconds before (2026-11-29 09:59:50). The form token comes
 * from the widget route, so a test renders no page before it sends the form. The spam rules themselves are covered by
 * FeedbackSpamCheckerTest, the parsing of the page context by FeedbackSubmissionInputTest, and a signed-in user's
 * submission by SendFeedbackStoryTest.
 */
#[ResetDatabase]
final class FeedbackSubmitControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use CookieConsentTestHelper;
    use DeniesRateLimiter;

    private const string RENDERED_AT = '2026-11-29 09:59:50';

    /** A page that guests and signed-in users can open. */
    private const string PAGE = '/cookies/preferences';

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime('2026-11-29 10:00:00');
    }

    public function testGuestCanSubmitFeedback(): void
    {
        $client = $this->guestClient();

        $this->submitFeedback($client, [
            'guestEmail' => 'alpha-tester@example.test',
            'category' => 'bug',
            'message' => 'Something broke on the dashboard.',
        ]);

        self::assertResponseRedirects(self::PAGE);
        $client->followRedirect();
        self::assertSelectorExists('.alert-success');
        $feedback = $this->feedbackRepository()->findOneBy([]);
        self::assertNotNull($feedback);
        self::assertSame('Something broke on the dashboard.', $feedback->getMessage());
        self::assertSame(Kernel::APP_VERSION, $feedback->getAppVersion());
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function invalidSubmissions(): iterable
    {
        yield 'guest without email' => [['guestEmail' => '', 'category' => 'question', 'message' => 'Needs an email for guests.']];
        yield 'message above 4000 characters' => [['guestEmail' => 'toolong@example.test', 'category' => 'bug', 'message' => str_repeat('a', 4001)]];
    }

    /** @param array<string, string> $fields */
    #[DataProvider('invalidSubmissions')]
    public function testInvalidSubmissionIsNotStoredAndShowsTheValidationFlash(array $fields): void
    {
        $client = $this->guestClient();

        $this->submitFeedback($client, $fields);

        self::assertResponseRedirects(self::PAGE);
        $client->followRedirect();
        self::assertSelectorExists('.alert-danger');
        self::assertSame(0, $this->feedbackRepository()->count([]));
    }

    public function testSubmissionRedirectsBackToThePageAndStoresItsContext(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]));
        $target = '/explore/hospital?search=clinic';

        $this->submitFeedback($client, [
            '_redirect_target' => $target,
            '_source_route' => 'app_explore_hospital_list',
            '_source_route_params' => '{"id":1,"_locale":"de"}',
            'extraContext' => '{"tab":"map"}',
            'category' => 'bug',
            'message' => 'List filters break after refresh.',
        ]);

        self::assertResponseRedirects($target);
        $feedback = $this->feedbackRepository()->findOneBy([]);
        self::assertNotNull($feedback);
        self::assertSame('app_explore_hospital_list', $feedback->getRouteName());
        self::assertSame('http://localhost/explore/hospital?search=clinic', $feedback->getPageUrl());
        self::assertSame(['route_params' => ['id' => 1], 'extra' => ['tab' => 'map']], $feedback->getContext());
    }

    public function testWidgetForGuestsAsksForTheEmailAndCarriesTheHoneypotAndRenderTime(): void
    {
        $client = $this->guestClient();

        $client->request(Request::METHOD_GET, '/_ui/feedback/widget');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="feedback_submit[guestEmail]"]');
        self::assertSelectorExists('.visually-hidden[aria-hidden="true"] input[name="feedback_submit[subject]"][tabindex="-1"][autocomplete="off"]');
        self::assertSame(
            (string) new \DateTimeImmutable('2026-11-29 10:00:00')->getTimestamp(),
            $client->getCrawler()->filter('input[name="feedback_submit[renderedAt]"]')->attr('value'),
        );
    }

    public function testWidgetForSignedInUsersDoesNotAskForAnEmail(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]));

        $client->request(Request::METHOD_GET, '/_ui/feedback/widget');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('input[name="feedback_submit[guestEmail]"]');
    }

    /** @return iterable<string, array{string}> */
    public static function honeypotFields(): iterable
    {
        yield 'hidden website field' => ['website'];
        yield 'visually hidden subject field' => ['subject'];
    }

    #[DataProvider('honeypotFields')]
    public function testFilledHoneypotIsSilentlyDropped(string $field): void
    {
        $client = $this->guestClient();

        $this->submitFeedback($client, [
            'guestEmail' => 'honeypot@example.test',
            'category' => 'bug',
            'message' => 'Bots fill every field.',
            $field => 'https://spammer.example',
        ]);

        self::assertResponseRedirects(self::PAGE);
        $client->followRedirect();
        self::assertSelectorExists('.alert-success');
        self::assertSame(0, $this->feedbackRepository()->count([]));
    }

    public function testSuspectedSpamIsQuarantinedWithoutNotification(): void
    {
        $client = $this->guestClient();
        UserFactory::new()->asAdmin()->create(['email' => 'quarantine-admin@example.test']);

        $this->submitFeedback($client, [
            '_source_route' => '',
            'guestEmail' => 'token-bot@example.test',
            'category' => 'bug',
            'message' => 'MEYJTJ679293MARTHHDF',
        ]);

        self::assertResponseRedirects(self::PAGE);
        $client->followRedirect();
        self::assertSelectorExists('.alert-success', 'the response does not tell the sender about the quarantine');
        self::assertSelectorTextNotContains('body', 'quarantine');
        $feedback = $this->feedbackRepository()->findOneBy([]);
        self::assertNotNull($feedback);
        self::assertTrue($feedback->isQuarantined());
        self::assertSame(0, (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM notification'));
        self::assertEmailCount(0);
    }

    public function testRepeatedMessageFromAnotherAddressWithoutPageContextIsQuarantined(): void
    {
        $client = $this->guestClient();
        $this->storeGuestFeedback('first-bot@example.test', 'Hola, quería saber tu precio.');

        $this->submitFeedback($client, [
            '_source_route' => '',
            'guestEmail' => 'second-bot@example.test',
            'category' => 'bug',
            'message' => 'Hola, quería saber tu precio.',
        ]);

        self::assertResponseRedirects(self::PAGE);
        $second = $this->feedbackRepository()->findOneBy(['guestEmail' => 'second-bot@example.test']);
        self::assertNotNull($second);
        self::assertSame(['missing_page_context', 'duplicate_message'], $second->getClassificationReasons());
    }

    public function testSignedInUserAboveTheSubmitLimitIsWarned(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $client->loginUser($user);
        // Signed-in users are limited per account, without the IP address in the key (#1910).
        $this->denyRateLimiter('limiter.feedback_submit', \sprintf('feedback_user_%d', (int) $user->getId()));

        $this->submitFeedback($client, ['category' => 'bug', 'message' => 'One more report.']);

        self::assertResponseRedirects(self::PAGE);
        $client->followRedirect();
        self::assertSelectorExists('.alert-warning');
        self::assertSame(0, $this->feedbackRepository()->count([]));
    }

    /**
     * Key prefix, then purpose and value of the keyed hash (#1910, #1982): no raw or sha1() IP address in the key.
     *
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function guestLimits(): iterable
    {
        yield 'submit limit' => ['limiter.feedback_submit', 'feedback_ip_', 'ip', '127.0.0.1'];
        yield 'anonymous IP limit' => ['limiter.feedback_submit_anonymous_ip', 'anon_ip_', 'ip', '127.0.0.1'];
        yield 'anonymous email limit' => ['limiter.feedback_submit_anonymous_email', 'anon_email_', 'email', 'guest@example.test'];
    }

    #[DataProvider('guestLimits')]
    public function testGuestAboveALimitSeesSuccessButNothingIsStored(string $limiter, string $keyPrefix, string $purpose, string $value): void
    {
        $client = $this->guestClient();
        $client->disableReboot();
        $this->denyRateLimiter($limiter, $keyPrefix.self::getContainer()->get(KeyedHash::class)->of($purpose, $value));

        $this->submitFeedback($client, ['guestEmail' => 'Guest@example.test', 'category' => 'bug', 'message' => 'One more report.']);

        self::assertResponseRedirects(self::PAGE);
        $client->followRedirect();
        self::assertSelectorExists('.alert-success');
        self::assertSame(0, $this->feedbackRepository()->count([]));
    }

    private function guestClient(): KernelBrowser
    {
        $client = self::createClient();
        $this->acceptEssentialCookiesOnly($client);

        return $client;
    }

    /**
     * Opens the widget for its token and sends the form. In a browser, the widget script fills the page context
     * (feedback-context_controller.js); here the source route defaults to the start page.
     *
     * @param array<string, string> $fields keys without the feedback_submit prefix
     */
    private function submitFeedback(KernelBrowser $client, array $fields): void
    {
        $crawler = $client->request(Request::METHOD_GET, '/_ui/feedback/widget');
        $values = [
            'feedback_submit[_redirect_target]' => self::PAGE,
            'feedback_submit[_source_route]' => 'app_default',
            'feedback_submit[renderedAt]' => (string) new \DateTimeImmutable(self::RENDERED_AT)->getTimestamp(),
        ];
        foreach ($fields as $name => $value) {
            $values[\sprintf('feedback_submit[%s]', $name)] = $value;
        }

        $client->submit($crawler->filter('#feedbackOffcanvas form')->form($values));
    }

    private function storeGuestFeedback(string $guestEmail, string $message): void
    {
        $feedback = new Feedback()
            ->setCategory(FeedbackCategory::BUG)
            ->setMessage($message)
            ->setGuestEmail($guestEmail)
            ->setPageUrl('http://localhost/')
            ->setMessageFingerprint(FeedbackMessageFingerprint::fromMessage($message));
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($feedback);
        $entityManager->flush();
    }

    private function feedbackRepository(): FeedbackRepository
    {
        return self::getContainer()->get(FeedbackRepository::class);
    }
}
