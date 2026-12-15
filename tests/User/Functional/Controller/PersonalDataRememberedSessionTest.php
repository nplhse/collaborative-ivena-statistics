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
 * #2508: a session restored from the remember-me cookie may open "Your data", but confirms the password before a
 * download.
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
            self::assertSelectorTextContains('h2', 'Confirm your password');
            self::assertResponseHeaderSame('Content-Type', 'text/html; charset=UTF-8');
        }

        $csrfToken = $client->getCrawler()->filter('form:not([action="/logout"]) input[name="_csrf_token"]')->attr('value');
        self::assertIsString($csrfToken);
        $client->request(Request::METHOD_POST, '/login/confirm', [
            'confirm_password' => ['password' => 'password'],
            '_csrf_token' => $csrfToken,
        ]);

        // The client follows the redirect back to the download that asked for the confirmation.
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertStringContainsString('attachment', (string) $client->getResponse()->headers->get('Content-Disposition'));
    }
}
