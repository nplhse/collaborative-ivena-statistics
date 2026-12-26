<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Security;

use App\Allocation\Domain\Entity\HospitalAccessGrant;
use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Domain\HospitalPermissionMask;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Allocation\Infrastructure\Repository\HospitalAccessGrantRepository;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Tests\Support\Security\CsrfTokens;
use App\Tests\Support\Security\PasswordLogin;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class HospitalAccessGrantAccessTest extends WebTestCase
{
    use CsrfTokens;

    public function testOwnerSeesTheAccessGrantMatrixWithTheGrantees(): void
    {
        $client = self::createClient();

        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'], 'username' => 'grant-candidate']);
        $grantee = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'], 'username' => 'matrix-user', 'displayName' => 'Mara Matrix']);
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        $hospital = HospitalFactory::createOne(['owner' => $owner]);
        HospitalAccessGrantFactory::createOne([
            'hospital' => $hospital,
            'user' => $grantee,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::View]),
            'createdBy' => $owner,
        ]);

        PasswordLogin::loginUser($client, $owner);
        $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit/access');

        self::assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('User permissions', $content);
        self::assertStringContainsString('Access Statistics', $content);
        self::assertStringContainsString('access-grants-matrix__permission-label', $content);
        self::assertStringContainsString('Manage access', $content);
        self::assertStringContainsString('/hospitals/'.$hospital->getId().'/edit/access', $content);
        self::assertStringContainsString('Grant access', $content);
        self::assertStringNotContainsString('<datalist', $content);
        // Grantees appear by display name with their avatar.
        self::assertSelectorTextSame('.access-grants-matrix__user-th', 'User');
        self::assertSelectorExists('.access-grants-matrix__user-td[title="Mara Matrix · @matrix-user"]');
        self::assertSelectorTextContains('.access-grants-matrix__user-td a', 'Mara Matrix');
        self::assertSelectorTextSame('.access-grants-matrix__user-td .avatar.avatar-xs', 'MM');
        self::assertStringContainsString('aria-label="Mara Matrix has', $content);
    }

    public function testOwnerCanCreateAccessGrantViaHiddenUserId(): void
    {
        $client = self::createClient();

        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $candidate = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'], 'username' => 'grant-candidate']);
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        $hospital = HospitalFactory::createOne(['owner' => $owner]);

        PasswordLogin::loginUser($client, $owner);
        $crawler = $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit/access/new');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('datalist-chooser', (string) $client->getResponse()->getContent());

        $form = $crawler->filter('form:not([action="/logout"])')->form([
            'hospital_access_grant[user]' => (string) $candidate->getId(),
            'hospital_access_grant[permissionChoices]' => [(string) HospitalPermission::View->value],
        ]);

        $client->submit($form);

        self::assertResponseRedirects('/hospitals/'.$hospital->getId().'/edit/access');

        /** @var HospitalAccessGrantRepository $repository */
        $repository = self::getContainer()->get(HospitalAccessGrantRepository::class);
        $grant = $repository->findForUserAndHospital($candidate, $hospital);

        self::assertNotNull($grant);
        self::assertTrue(HospitalPermissionMask::has($grant->getPermissions(), HospitalPermission::View));
    }

    public function testOwnerCanEditAccessGrantPermissions(): void
    {
        $client = self::createClient();

        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $grantee = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'], 'username' => 'grant-edit-user']);
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        $hospital = HospitalFactory::createOne(['owner' => $owner]);

        $grant = HospitalAccessGrantFactory::createOne([
            'hospital' => $hospital,
            'user' => $grantee,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::View]),
            'createdBy' => $owner,
        ]);

        PasswordLogin::loginUser($client, $owner);
        $crawler = $client->request(
            Request::METHOD_GET,
            '/hospitals/'.$hospital->getId().'/edit/access/'.$grant->getId(),
        );
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('grant-edit-user', (string) $client->getResponse()->getContent());

        $form = $crawler->filter('form:not([action="/logout"])')->form([
            'hospital_access_grant[permissionChoices]' => [
                (string) HospitalPermission::View->value,
                (string) HospitalPermission::Statistics->value,
            ],
        ]);

        $client->submit($form);

        self::assertResponseRedirects('/hospitals/'.$hospital->getId().'/edit/access');

        /** @var HospitalAccessGrantRepository $repository */
        $repository = self::getContainer()->get(HospitalAccessGrantRepository::class);
        $updatedGrant = $repository->findForUserAndHospital($grantee, $hospital);

        self::assertNotNull($updatedGrant);
        self::assertTrue(HospitalPermissionMask::has($updatedGrant->getPermissions(), HospitalPermission::Statistics));
    }

    public function testOwnerCanDeleteAccessGrant(): void
    {
        $client = self::createClient();

        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $grantee = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'], 'username' => 'grant-delete-user']);
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        $hospital = HospitalFactory::createOne(['owner' => $owner]);

        $grant = HospitalAccessGrantFactory::createOne([
            'hospital' => $hospital,
            'user' => $grantee,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::View]),
            'createdBy' => $owner,
        ]);

        PasswordLogin::loginUser($client, $owner);
        $crawler = $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit/access');
        self::assertResponseIsSuccessful();

        $deleteForm = $crawler->filter('form[action$="/edit/access/'.$grant->getId().'/delete"]')->form();
        $client->submit($deleteForm);

        self::assertResponseRedirects('/hospitals/'.$hospital->getId().'/edit/access');

        /** @var HospitalAccessGrantRepository $repository */
        $repository = self::getContainer()->get(HospitalAccessGrantRepository::class);

        self::assertNull($repository->findForUserAndHospital($grantee, $hospital));
    }

    /** #2455: changing a grant needs a recent sign-in; an older one confirms the password on the login page first. */
    public function testAnOlderSignInConfirmsThePasswordBeforeAGrantIsDeleted(): void
    {
        $client = self::createClient();

        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $grantee = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        $hospital = HospitalFactory::createOne(['owner' => $owner]);
        $grant = HospitalAccessGrantFactory::createOne([
            'hospital' => $hospital,
            'user' => $grantee,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::View]),
            'createdBy' => $owner,
        ]);

        PasswordLogin::loginUser($client, $owner, Clock::get()->now()->modify('-2 hours -1 second'));
        $crawler = $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit/access');
        $client->submit($crawler->filter('form[action$="/edit/access/'.$grant->getId().'/delete"]')->form());

        self::assertResponseRedirects('/login');
        self::assertNotNull(self::getContainer()->get(HospitalAccessGrantRepository::class)->findForUserAndHospital($grantee, $hospital));
    }

    public function testLegacyAccessGrantsUrlRedirectsToEditAccess(): void
    {
        $client = self::createClient();

        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        $hospital = HospitalFactory::createOne(['owner' => $owner]);

        PasswordLogin::loginUser($client, $owner);
        $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/access-grants');

        self::assertResponseRedirects('/hospitals/'.$hospital->getId().'/edit/access', Response::HTTP_MOVED_PERMANENTLY);
    }

    /**
     * Paths with the id of the hospital and, where needed, of the grant. Who may manage grants is in HospitalVoterTest.
     *
     * @return iterable<string, array{string}>
     */
    public static function managementPages(): iterable
    {
        yield 'overview' => ['/hospitals/%d/edit/access'];
        yield 'new grant' => ['/hospitals/%d/edit/access/new'];
        yield 'edit grant' => ['/hospitals/%d/edit/access/%d'];
    }

    #[DataProvider('managementPages')]
    public function testNonOwnerCannotManageAccessGrants(string $path): void
    {
        $client = self::createClient();
        $grant = $this->grantOfAnotherHospital();
        PasswordLogin::loginUser($client, $this->participant());

        $client->request(Request::METHOD_GET, sprintf($path, (int) $grant->getHospital()?->getId(), (int) $grant->getId()));

        self::assertResponseStatusCodeSame(403);
    }

    public function testNonOwnerCannotDeleteAnAccessGrant(): void
    {
        $client = self::createClient();
        $grant = $this->grantOfAnotherHospital();
        $grantId = (int) $grant->getId();
        PasswordLogin::loginUser($client, $this->participant());

        $client->request(
            Request::METHOD_POST,
            sprintf('/hospitals/%d/edit/access/%d/delete', (int) $grant->getHospital()?->getId(), $grantId),
            ['_token' => $this->csrfToken($client, 'delete_access_grant_'.$grantId)],
        );

        self::assertResponseStatusCodeSame(403);
        self::assertNotNull(self::getContainer()->get(HospitalAccessGrantRepository::class)->find($grantId));
    }

    public function testAGrantOfAnotherHospitalIsNotFoundUnderTheOwnHospital(): void
    {
        $client = self::createClient();
        $grant = $this->grantOfAnotherHospital();
        $owner = $this->participant();
        $ownHospital = HospitalFactory::createOne(['owner' => $owner]);
        PasswordLogin::loginUser($client, $owner);

        $client->request(Request::METHOD_GET, sprintf('/hospitals/%d/edit/access/%d', (int) $ownHospital->getId(), (int) $grant->getId()));

        self::assertResponseStatusCodeSame(404);
    }

    public function testAdminCanViewAccessGrantMatrix(): void
    {
        $client = self::createClient();

        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        $hospital = HospitalFactory::createOne(['owner' => $owner]);
        $admin = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_ADMIN']]);

        PasswordLogin::loginUser($client, $admin);
        $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit/access');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('User permissions', (string) $client->getResponse()->getContent());
    }

    public function testGranteeWithStatisticsButWithoutBenchmarkingCannotUseBenchmarkingScope(): void
    {
        $client = self::createClient();

        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $grantee = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        $hospital = HospitalFactory::createOne(['owner' => $owner]);

        HospitalAccessGrantFactory::createOne([
            'hospital' => $hospital,
            'user' => $grantee,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::Statistics]),
            'createdBy' => $owner,
        ]);

        $access = $client->getContainer()->get(HospitalAccessInterface::class);

        self::assertTrue($access->canUseMyHospitalsScope($grantee));
        self::assertFalse($access->canUseBenchmarkingScope($grantee));
    }

    private function participant(): User
    {
        return UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
    }

    private function grantOfAnotherHospital(): HospitalAccessGrant
    {
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        $owner = $this->participant();

        return HospitalAccessGrantFactory::createOne([
            'hospital' => HospitalFactory::createOne(['owner' => $owner]),
            'user' => $this->participant(),
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::View]),
            'createdBy' => $owner,
        ]);
    }
}
