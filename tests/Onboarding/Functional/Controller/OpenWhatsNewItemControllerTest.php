<?php

declare(strict_types=1);

namespace App\Tests\Onboarding\Functional\Controller;

use App\Onboarding\Domain\Entity\WhatsNewRelease;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Opening an item of the "What's new for you" card (#2476): recorded once per user, release and item, then forwarded
 * to the item's own page. Now is 2026-11-22 10:00; v0.3 was installed on 2026-11-21.
 */
#[ResetDatabase]
final class OpenWhatsNewItemControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime('2026-11-22 10:00:00');
    }

    public function testOpeningAnItemIsRecordedOnceAndForwardsToItsPage(): void
    {
        $client = self::createClient();
        $this->installRelease();
        $user = $this->userCreated('2026-10-01 08:00:00');
        $client->loginUser($user);

        $this->openFromTheCard($client, 'settings_overview');
        self::assertResponseRedirects('/settings');

        self::mockTime('2026-11-22 11:30:00');
        $this->openFromTheCard($client, 'settings_overview');
        self::assertResponseRedirects('/settings');

        self::assertSame(
            [['release_key' => 'v0.3', 'item_key' => 'settings_overview', 'clicked_at' => '2026-11-22 10:00:00']],
            $this->clicks($user),
            'one row with the time of the first click',
        );
    }

    public function testEachItemIsRecordedOnItsOwn(): void
    {
        $client = self::createClient();
        $this->installRelease();
        $user = $this->userCreated('2026-10-01 08:00:00');
        $client->loginUser($user);

        $this->openFromTheCard($client, 'display_name');
        self::assertResponseRedirects('/settings/account');
        $this->openFromTheCard($client, 'settings_overview');

        self::assertSame(['display_name', 'settings_overview'], array_column($this->clicks($user), 'item_key'));
    }

    public function testOpeningNeedsAValidToken(): void
    {
        $client = self::createClient();
        $this->installRelease();
        $user = $this->userCreated('2026-10-01 08:00:00');
        $client->loginUser($user);

        $client->request(Request::METHOD_POST, '/whats-new/v0.3/items/settings_overview/open', ['_token' => 'invalid']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->clicks($user));
    }

    public function testOpeningIsNotPossibleWithGet(): void
    {
        $client = self::createClient();
        $this->installRelease();
        $user = $this->userCreated('2026-10-01 08:00:00');
        $client->loginUser($user);

        $client->request(Request::METHOD_GET, '/whats-new/v0.3/items/settings_overview/open');

        // The route takes POST only; the GET request falls through to the content pages and finds none.
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->clicks($user));
    }

    /**
     * Unknown items, items of another release, items that do not apply to the user and accounts created after the
     * release are refused; the target is never taken from the request.
     */
    public function testOnlyItemsOfTheUsersCardCanBeOpened(): void
    {
        $client = self::createClient();
        $this->installRelease();
        $user = $this->userCreated('2026-10-01 08:00:00');
        $newcomer = $this->userCreated('2026-11-21 12:00:00');

        $client->loginUser($user);
        foreach (['unknown', 'my_hospitals'] as $itemKey) {
            $this->post($client, 'v0.3', $itemKey);
            self::assertResponseStatusCodeSame(404, $itemKey);
        }
        $this->post($client, 'v9.9', 'settings_overview');
        self::assertResponseStatusCodeSame(404);

        $client->loginUser($newcomer);
        $this->post($client, 'v0.3', 'settings_overview');
        self::assertResponseStatusCodeSame(404);

        self::assertSame([], $this->clicks($user));
        self::assertSame([], $this->clicks($newcomer));
    }

    private function openFromTheCard(KernelBrowser $client, string $itemKey): void
    {
        $crawler = $client->request(Request::METHOD_GET, '/');
        self::assertResponseIsSuccessful();
        $client->submit($crawler->filter(\sprintf('[data-testid="whats-new-open-%s"]', $itemKey))->form());
    }

    /**
     * Stores the item's token in the session that loginUser() opened, as the card does when it renders the item.
     */
    private function post(KernelBrowser $client, string $releaseKey, string $itemKey): void
    {
        $container = $client->getContainer();
        $session = $container->get('session.factory')->createSession();
        $session->setId((string) $client->getCookieJar()->get($session->getName())?->getValue());
        $request = new Request();
        $request->setSession($session);
        $container->get('request_stack')->push($request);
        try {
            $token = (string) $container->get('security.csrf.token_manager')->getToken('whats_new_open_'.$releaseKey.'_'.$itemKey)->getValue();
            $session->save();
        } finally {
            $container->get('request_stack')->pop();
        }

        $client->request(Request::METHOD_POST, \sprintf('/whats-new/%s/items/%s/open', $releaseKey, $itemKey), ['_token' => $token]);
    }

    /**
     * @return list<array{release_key: string, item_key: string, clicked_at: string}>
     */
    private function clicks(User $user): array
    {
        /** @var list<array{release_key: string, item_key: string, clicked_at: string}> $rows */
        $rows = self::getContainer()->get(Connection::class)->fetchAllAssociative(
            'SELECT release_key, item_key, clicked_at FROM user_whats_new_item_click WHERE user_id = ? ORDER BY item_key',
            [$user->getId()],
        );

        return $rows;
    }

    private function userCreated(string $createdAt): User
    {
        $user = UserFactory::createOne(['createdAt' => new \DateTimeImmutable($createdAt)]);
        $user->setCreatedAt(new \DateTimeImmutable($createdAt));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        return $user;
    }

    private function installRelease(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $release = $entityManager->find(WhatsNewRelease::class, 'v0.3');
        if ($release instanceof WhatsNewRelease) {
            $release->setInstalledAt(new \DateTimeImmutable('2026-11-21 00:00:00'));
        } else {
            $entityManager->persist(new WhatsNewRelease('v0.3', new \DateTimeImmutable('2026-11-21 00:00:00')));
        }

        // Only v0.3 here: the migration of v0.4 installs it when the test database is built.
        $entityManager->getConnection()->executeStatement("DELETE FROM whats_new_release WHERE release_key <> 'v0.3'");
        $entityManager->flush();
    }
}
