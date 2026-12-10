<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Shared\Infrastructure\Locale\LocaleCookieManager;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Admin URLs of entities that no longer exist lead back to the list instead of a 500 (#2439).
 */
#[ResetDatabase]
final class MissingAdminEntityTest extends WebTestCase
{
    use Factories;

    private const int MISSING_ID = 987654;

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function missingEntityUrls(): iterable
    {
        foreach (['user', 'feedback'] as $crud) {
            yield $crud.' detail' => [Request::METHOD_GET, '/admin/'.$crud.'/'.self::MISSING_ID, '/admin/'.$crud];
            yield $crud.' edit' => [Request::METHOD_GET, '/admin/'.$crud.'/'.self::MISSING_ID.'/edit', '/admin/'.$crud];
            yield $crud.' delete' => [Request::METHOD_POST, '/admin/'.$crud.'/'.self::MISSING_ID.'/delete', '/admin/'.$crud];
        }
    }

    #[DataProvider('missingEntityUrls')]
    public function testAMissingEntityRedirectsToTheListWithAMessage(string $method, string $url, string $listUrl): void
    {
        $client = $this->loggedInAdmin('en');

        $client->request($method, $url);

        self::assertResponseRedirects($listUrl);
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#flash-messages', 'This entry no longer exists. It may have been deleted.');
    }

    public function testTheMessageIsTranslated(): void
    {
        $client = $this->loggedInAdmin('de');
        // The user locale is only read on the first request after loginUser(); the cookie keeps it for the redirect.
        $client->getCookieJar()->set(new Cookie(LocaleCookieManager::COOKIE_NAME, 'de'));

        $client->request(Request::METHOD_GET, '/admin/user/'.self::MISSING_ID);
        $client->followRedirect();

        self::assertSelectorTextContains('#flash-messages', 'Dieser Eintrag existiert nicht mehr. Er wurde möglicherweise gelöscht.');
    }

    public function testAnExistingEntityIsStillShown(): void
    {
        $client = $this->loggedInAdmin('en');
        $user = UserFactory::createOne(['username' => 'still-there']);

        $client->request(Request::METHOD_GET, '/admin/user/'.$user->getId());

        self::assertResponseIsSuccessful();
    }

    private function loggedInAdmin(string $locale): KernelBrowser
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'missing-entity-admin', 'locale' => $locale]));

        return $client;
    }
}
