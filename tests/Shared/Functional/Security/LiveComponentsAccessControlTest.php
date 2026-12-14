<?php

declare(strict_types=1);

namespace App\Tests\Shared\Functional\Security;

use App\Tests\Support\Security\InteractsWithAuthenticatedUser;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The `/_components` route of Live Components is behind `access_control` (signed-in users only).
 */
#[ResetDatabase]
final class LiveComponentsAccessControlTest extends WebTestCase
{
    use Factories;
    use InteractsWithAuthenticatedUser;

    #[DataProvider('componentRequests')]
    public function testGuestsAreSentToTheLogin(string $method, string $component): void
    {
        $client = self::createClient();

        $client->request($method, '/_components/'.$component);

        self::assertResponseRedirects('/login');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function componentRequests(): iterable
    {
        foreach (['AnalysisExplorerShell', 'BenchmarkSelectionForm', 'TopListComparisonSelectionForm'] as $component) {
            yield $component.' render' => [Request::METHOD_GET, $component];
            yield $component.' action' => [Request::METHOD_POST, $component];
        }
    }

    /**
     * The component route itself answers: a render request without props is refused with 405 by Live Components,
     * which a guest never reaches.
     */
    public function testSignedInUsersPassTheAccessControl(): void
    {
        $client = self::createClient();
        $this->loginAsRoleUser($client);

        $client->request(Request::METHOD_GET, '/_components/AnalysisExplorerShell');

        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
    }
}
