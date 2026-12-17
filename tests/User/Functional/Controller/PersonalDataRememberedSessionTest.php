<?php

declare(strict_types=1);

namespace App\Tests\User\Functional\Controller;

use App\Tests\Support\Browser\CookieConsentTestHelper;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Browser\Test\HasBrowser;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * #2508: a session restored from the remember-me cookie may open "Your data", but confirms the password on the login
 * page before a download (#2455).
 */
#[ResetDatabase]
final class PersonalDataRememberedSessionTest extends WebTestCase
{
    use CookieConsentTestHelper;
    use Factories;
    use HasBrowser;

    public function testARememberedSessionSeesThePageButConfirmsThePasswordBeforeADownload(): void
    {
        UserFactory::createOne(['username' => 'remember-data-user', 'email' => 'remember-data@example.test', 'isVerified' => true]);
        $client = $this->browser()->client();
        $this->loginWithRememberMe($client, 'remember-data-user');
        $cookies = $this->extractRememberMeSessionCookies($client);
        $this->useRememberMeSessionOnly($client, $cookies['rememberMe'], $cookies['consentSubject']);

        $client->request(Request::METHOD_GET, '/settings/personal-data');
        self::assertResponseIsSuccessful();

        foreach (['/settings/personal-data/download', '/settings/personal-data/texts'] as $download) {
            $client->request(Request::METHOD_GET, $download);
            self::assertRouteSame('app_login');
            self::assertSelectorExists('[data-test="re-authentication-account"]');
            self::assertResponseHeaderSame('Content-Type', 'text/html; charset=UTF-8');
        }

        $client->submit($client->getCrawler()->selectButton('Continue')->form(['login[password]' => 'password']));

        // The client follows the redirect back to the download that asked for the confirmation.
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertStringContainsString('attachment', (string) $client->getResponse()->headers->get('Content-Disposition'));
    }
}
