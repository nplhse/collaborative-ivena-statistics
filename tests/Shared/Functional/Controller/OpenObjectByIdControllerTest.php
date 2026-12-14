<?php

declare(strict_types=1);

namespace App\Tests\Shared\Functional\Controller;

use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Tests\Support\Security\InteractsWithAuthenticatedUser;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Opening an Explore object by its numeric ID (#1354): redirect for admins, not found for everyone else.
 *
 * Which detail pages carry #[OpensById]: Integration/UI/Http/OpensByIdTargetsTest.
 */
#[ResetDatabase]
final class OpenObjectByIdControllerTest extends WebTestCase
{
    use Factories;
    use InteractsWithAuthenticatedUser;

    public function testAdminIsRedirectedFromTheIdToTheCanonicalUrlAndSeesTheId(): void
    {
        $client = $this->createClientAsAdmin();
        $infection = InfectionFactory::createOne(['name' => 'MRSA']);

        $client->request(Request::METHOD_GET, '/explore/infection/'.$infection->getId());

        self::assertResponseRedirects('/explore/infection/'.$infection->getPublicIdString(), 302);
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="admin-object-id"]', (string) $infection->getId());
    }

    public function testAdminIsRedirectedFromAUserIdToTheUsername(): void
    {
        $client = $this->createClientAsAdmin();
        $user = UserFactory::createOne(['username' => 'Ada.Lovelace']);

        $client->request(Request::METHOD_GET, '/explore/user/'.$user->getId());

        self::assertResponseRedirects('/explore/user/Ada.Lovelace', 302);
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="admin-object-id"]', (string) $user->getId());
    }

    public function testParticipantsGetNotFoundForExistingIds(): void
    {
        $client = $this->createClientAsParticipant();
        $infection = InfectionFactory::createOne(['name' => 'MRSA']);

        $client->request(Request::METHOD_GET, '/explore/infection/'.$infection->getId());

        self::assertResponseStatusCodeSame(404);
    }

    public function testParticipantsDoNotSeeTheIdOnTheDetailPage(): void
    {
        $client = $this->createClientAsParticipant();
        $infection = InfectionFactory::createOne(['name' => 'MRSA']);

        $client->request(Request::METHOD_GET, '/explore/infection/'.$infection->getPublicIdString());

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="admin-object-id"]');
    }

    public function testParticipantsGetNotFoundForUserIds(): void
    {
        $client = $this->createClientAsParticipant();
        $user = UserFactory::createOne(['username' => 'Ada.Lovelace']);

        $client->request(Request::METHOD_GET, '/explore/user/'.$user->getId());

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notFoundPaths(): iterable
    {
        yield 'unknown id' => ['/explore/infection/999999'];
        yield 'unknown type' => ['/explore/unknown_type/1'];
        yield 'page without the attribute' => ['/explore/glossary/1'];
    }

    #[DataProvider('notFoundPaths')]
    public function testUnknownIdsTypesAndPagesWithoutTheAttributeAreNotFound(string $path): void
    {
        $client = $this->createClientAsAdmin();

        $client->request(Request::METHOD_GET, $path);

        self::assertResponseStatusCodeSame(404);
    }

    public function testLegacyDigitsOnlyUsernameIsNotFoundInsteadOfRedirectingInALoop(): void
    {
        $client = $this->createClientAsAdmin();
        $user = UserFactory::createOne(['username' => '4242']);

        $client->request(Request::METHOD_GET, '/explore/user/'.$user->getId());

        self::assertResponseStatusCodeSame(404);
    }

    private function createClientAsAdmin(): KernelBrowser
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_ADMIN']]));

        return $client;
    }
}
