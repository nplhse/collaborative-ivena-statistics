<?php

declare(strict_types=1);

namespace App\Tests\Support\Security;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;

/**
 * Valid CSRF tokens for a post the signed-in user is not offered a form for. An access test of a post needs one:
 * without it the token check answers 403 as well, and the test stays green when the permission check is gone.
 */
trait CsrfTokens
{
    /** Sign the user in first: the token is stored in the session of the browser's cookie. */
    private function csrfToken(KernelBrowser $client, string $tokenId): string
    {
        $container = $client->getContainer();
        $session = $container->get('session.factory')->createSession();
        $session->setId((string) $client->getCookieJar()->get($session->getName())?->getValue());
        $request = new Request();
        $request->setSession($session);
        $container->get('request_stack')->push($request);
        try {
            $token = $container->get('security.csrf.token_manager')->getToken($tokenId)->getValue();
            $session->save();
        } finally {
            $container->get('request_stack')->pop();
        }

        return $token;
    }
}
