<?php

declare(strict_types=1);

namespace App\Tests\Support\Browser;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\Request;

/**
 * Impersonation is a POST to /impersonate with a stateless CSRF token (#2572). The token is valid with a same-origin
 * Origin header, or with the double-submit cookie that assets/controllers/csrf-protection_controller.js sets in the
 * browser.
 */
trait ImpersonationTestHelper
{
    private const string SAME_ORIGIN = 'http://localhost';

    protected function impersonate(KernelBrowser $client, string $identifier): void
    {
        $client->request(Request::METHOD_POST, '/impersonate', ['_switch_user' => $identifier, '_csrf_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => self::SAME_ORIGIN]);
    }

    protected function exitImpersonation(KernelBrowser $client): void
    {
        $client->request(Request::METHOD_POST, '/impersonate', ['_switch_user' => '_exit', '_csrf_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => self::SAME_ORIGIN]);
    }

    /**
     * Submits a form as the browser does with the csrf-protection controller: a random token in the token field and in a
     * cookie, plus the Origin header.
     */
    protected function submitWithDoubleSubmit(KernelBrowser $client, Form $form, string $tokenField = '_csrf_token'): void
    {
        $token = bin2hex(random_bytes(16));
        $cookieName = $form[$tokenField]->getValue();
        $form[$tokenField] = $token;
        $client->getCookieJar()->set(new Cookie($cookieName.'_'.$token, $cookieName));
        $client->submit($form, [], ['HTTP_ORIGIN' => self::SAME_ORIGIN]);
    }
}
