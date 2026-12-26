<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Support;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Valid CSRF tokens for a post the signed-in user is not offered a form for.
 */
trait CsrfTokens
{
    /** The token is stored in the session of the last request, so request a page first. */
    private function csrfToken(KernelBrowser $client, string $tokenId): string
    {
        $requestStack = $client->getContainer()->get('request_stack');
        $request = $client->getRequest();
        $requestStack->push($request);
        try {
            $token = $client->getContainer()->get('security.csrf.token_manager')->getToken($tokenId)->getValue();
            $request->getSession()->save();

            return $token;
        } finally {
            $requestStack->pop();
        }
    }
}
