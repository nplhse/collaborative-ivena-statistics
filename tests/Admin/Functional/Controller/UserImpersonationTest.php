<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Shared\Infrastructure\Audit\Repository\AuditEntryRepository;
use App\Tests\Support\Browser\CookieConsentTestHelper;
use App\Tests\Support\Browser\ImpersonationTestHelper;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Impersonation starts on the user's detail page in the admin and ends in the user menu, both with a POST and a
 * stateless CSRF token (#2572). Which accounts may be impersonated: `SwitchUserSubscriberTest`.
 */
#[ResetDatabase]
final class UserImpersonationTest extends WebTestCase
{
    use CookieConsentTestHelper;
    use Factories;
    use ImpersonationTestHelper;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = self::createClient();
    }

    /**
     * A browser session that signed in with the double-submit cookie must keep using it: the token manager remembers the
     * proof per session. The buttons on the detail page and in the user menu therefore have to be real forms.
     */
    public function testAdminImpersonatesFromTheDetailPageAndEndsItInTheUserMenu(): void
    {
        $target = UserFactory::new()->asParticipant()->create(['username' => 'participant']);
        UserFactory::new()->asAdmin()->create(['username' => 'impersonator']);
        $this->client->getContainer()->get('cache.rate_limiter')->clear();
        $this->acceptEssentialCookiesOnly($this->client);

        $crawler = $this->client->request(Request::METHOD_GET, '/login');
        $this->submitWithDoubleSubmit($this->client, $crawler->selectButton('Sign in')->form([
            'login[username]' => 'impersonator',
            'login[password]' => 'password',
        ]));
        self::assertResponseRedirects();

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/user/'.$target->getId());
        $this->submitWithDoubleSubmit($this->client, $crawler->filter('form[action="/impersonate"] button')->form());
        self::assertResponseRedirects('/');

        $crawler = $this->client->request(Request::METHOD_GET, '/');
        self::assertSelectorExists('[data-testid="user-menu-avatar"].avatar-impersonating');
        self::assertStringContainsString('As: participant', (string) $crawler->filter('a[aria-label="Open user menu"] [data-controller="tooltip"]')->attr('title'));

        $this->submitWithDoubleSubmit($this->client, $crawler->filter('[data-testid="user-menu-exit-impersonation"]')->form());
        self::assertResponseRedirects('/');
        $this->client->request(Request::METHOD_GET, '/');
        self::assertSelectorNotExists('[data-testid="user-menu-exit-impersonation"]');
        self::assertSelectorTextContains('#user_name', 'impersonator');
    }

    public function testTheButtonIsOnlyOnTheDetailPageOfAccountsThatMayBeImpersonated(): void
    {
        $participant = UserFactory::new()->asParticipant()->create();
        $otherAdmin = UserFactory::new()->asAdmin()->create();
        $disabled = UserFactory::new()->asParticipant()->create(['isEnabled' => false]);
        $admin = UserFactory::new()->asAdmin()->create();
        $this->client->loginUser($admin);

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/user/'.$participant->getId());
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[action="/impersonate"]');
        self::assertCount(1, $form);
        self::assertSame($participant->getUserIdentifier(), $form->filter('input[name="_switch_user"]')->attr('value'));
        self::assertSame('csrf-protection', $form->filter('input[name="_csrf_token"]')->attr('data-controller'));
        self::assertStringContainsString('Impersonate', $form->filter('button')->text());

        foreach ([$otherAdmin, $disabled, $admin] as $user) {
            $this->client->request(Request::METHOD_GET, '/admin/user/'.$user->getId());
            self::assertSelectorNotExists('form[action="/impersonate"]');
        }

        $this->client->request(Request::METHOD_GET, '/admin/user');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-action-name="impersonate"]');
    }

    public function testImpersonationAndItsEndAreRecordedInTheAuditLog(): void
    {
        $target = UserFactory::new()->asParticipant()->create();
        $admin = UserFactory::new()->asAdmin()->create();
        $this->client->loginUser($admin);

        $this->impersonate($this->client, $target->getUserIdentifier());
        self::assertResponseRedirects('/');
        $this->exitImpersonation($this->client);
        self::assertResponseRedirects('/');

        $repository = self::getContainer()->get(AuditEntryRepository::class);
        foreach (['impersonate', 'impersonate_exit'] as $action) {
            $entries = $repository->findBy(['action' => $action]);
            self::assertCount(1, $entries, $action);
            self::assertSame(User::class, $entries[0]->getEntityClass());
            self::assertSame((string) $target->getId(), $entries[0]->getEntityId());
            self::assertSame($admin->getId(), $entries[0]->getActor()?->getId());
        }
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function postsWithoutSameOriginProof(): iterable
    {
        yield 'no Origin, no Referer, no cookie' => [[]];
        yield 'foreign Origin' => [['HTTP_ORIGIN' => 'https://evil.example']];
        yield 'foreign Referer' => [['HTTP_REFERER' => 'https://evil.example/page']];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('postsWithoutSameOriginProof')]
    public function testAPostWithoutSameOriginProofIsRejected(array $server): void
    {
        $target = UserFactory::new()->asParticipant()->create();
        $this->client->loginUser(UserFactory::new()->asAdmin()->create());

        $this->client->request(Request::METHOD_POST, '/impersonate', ['_switch_user' => $target->getUserIdentifier(), '_csrf_token' => 'csrf-token'], server: $server);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertCount(0, self::getContainer()->get(AuditEntryRepository::class)->findBy(['action' => 'impersonate']));
    }

    public function testAPostWithoutTokenIsRejected(): void
    {
        $target = UserFactory::new()->asParticipant()->create();
        $this->client->loginUser(UserFactory::new()->asAdmin()->create());

        $this->client->request(Request::METHOD_POST, '/impersonate', ['_switch_user' => $target->getUserIdentifier()], server: ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testTheOldLinksDoNothing(): void
    {
        $target = UserFactory::new()->asParticipant()->create();
        $this->client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'link-admin']));

        $this->client->request(Request::METHOD_GET, '/?_switch_user='.$target->getUserIdentifier());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#user_name', 'link-admin');

        $this->client->request(Request::METHOD_GET, '/impersonate?_switch_user='.$target->getUserIdentifier());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertCount(0, self::getContainer()->get(AuditEntryRepository::class)->findBy(['action' => 'impersonate']));
    }

    public function testNonAdminCannotImpersonate(): void
    {
        $target = UserFactory::createOne();
        $this->client->loginUser(UserFactory::createOne());

        $this->impersonate($this->client, $target->getUserIdentifier());

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testAdminCannotImpersonateOtherAdmin(): void
    {
        $targetAdmin = UserFactory::new()->asAdmin()->create();
        $this->client->loginUser(UserFactory::new()->asAdmin()->create());

        $this->impersonate($this->client, $targetAdmin->getUserIdentifier());

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testExitWithoutImpersonationDoesNotFail(): void
    {
        $this->client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'noop-exit-admin']));

        $this->exitImpersonation($this->client);
        self::assertResponseRedirects('/');
        $this->client->followRedirect();

        self::assertSelectorTextContains('#user_name', 'noop-exit-admin');
        self::assertCount(0, self::getContainer()->get(AuditEntryRepository::class)->findBy(['action' => 'impersonate_exit']));
    }

    public function testAnonymousExitRedirectsToLogin(): void
    {
        $this->exitImpersonation($this->client);

        self::assertResponseRedirects('/login');
    }

    public function testAPostWithoutTheParameterIsABadRequest(): void
    {
        $this->client->loginUser(UserFactory::new()->asAdmin()->create());

        $this->client->request(Request::METHOD_POST, '/impersonate', ['_csrf_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }
}
