<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Allocations;

use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\HttpFoundation\Request;

final class ListAllocationsAccessTest extends ListAllocationsControllerTestCase
{
    public function testListRedirectsWhenNotAuthenticated(): void
    {
        $client = self::createClient();
        $client->request(Request::METHOD_GET, '/explore/allocation');

        self::assertResponseRedirects('/login');
    }

    public function testListIsForbiddenWithoutParticipantRole(): void
    {
        $client = $this->createClientAsRoleUser();
        $client->request(Request::METHOD_GET, '/explore/allocation');

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * Without a hospital filter a participant sees only their own hospital's allocations (#1566) and cannot choose
     * "All hospitals": one allocation in the own hospital, one in a foreign one.
     */
    public function testWithoutFilterAParticipantSeesOnlyTheOwnHospitals(): void
    {
        $client = self::createClient();
        [$owner, $own] = $this->ownAndForeignAllocation('default');
        $client->loginUser($owner);

        $crawler = $client->request(Request::METHOD_GET, '/explore/allocation?limit=50');

        self::assertResponseIsSuccessful();
        self::assertSame([$own], $this->extractAllocationIds($crawler));
        self::assertCount(0, $crawler->filter('[data-testid="allocation-filter-hospital"] option[value=""]'));
        self::assertSame('my_hospitals', $crawler->filter('[data-testid="allocation-filter-hospital"] option[selected]')->attr('value'));
    }

    public function testWithoutFilterAnAdministratorSeesAllHospitals(): void
    {
        $client = self::createClient();
        [, $own, $foreign] = $this->ownAndForeignAllocation('admin');
        $client->loginUser(UserFactory::createOne(['username' => 'allocation-access-admin', 'roles' => ['ROLE_USER', 'ROLE_ADMIN']]));

        $crawler = $client->request(Request::METHOD_GET, '/explore/allocation?limit=50&sortBy=age&orderBy=asc');

        self::assertResponseIsSuccessful();
        self::assertSame([$own, $foreign], $this->extractAllocationIds($crawler));
        self::assertCount(1, $crawler->filter('[data-testid="allocation-filter-hospital"] option[value=""]'));
    }

    public function testAParticipantCannotOpenTheCaseFileOfAForeignHospital(): void
    {
        $client = self::createClient();
        [$owner, , $foreign] = $this->ownAndForeignAllocation('case-file');
        $client->loginUser($owner);

        $client->request(Request::METHOD_GET, '/explore/allocation/'.$foreign);

        self::assertResponseStatusCodeSame(403);
    }

    public function testParticipantWithoutHospitalSeesNoAllocationsAndTheAccessRequest(): void
    {
        $client = self::createClient();
        $this->ownAndForeignAllocation('none');
        $participant = UserFactory::createOne(['username' => 'allocation-access-none', 'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);

        $client->loginUser($participant);
        $crawler = $client->request(Request::METHOD_GET, '/explore/allocation?limit=50');

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->extractAllocationIds($crawler));
        self::assertCount(1, $crawler->filter('a[href="/hospitals/requests/new"]'));
    }

    /**
     * @return array{0: \App\User\Domain\Entity\User, 1: string, 2: string} owner, own and foreign allocation public id
     */
    private function ownAndForeignAllocation(string $prefix): array
    {
        $owner = UserFactory::createOne(['username' => $prefix.'-owner', 'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $otherOwner = UserFactory::createOne(['username' => $prefix.'-other-owner', 'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $state = StateFactory::createOne(['createdBy' => $owner, 'name' => $prefix.' State']);
        $dispatchArea = DispatchAreaFactory::createOne(['createdBy' => $owner, 'state' => $state, 'name' => $prefix.' Area']);
        $ownHospital = HospitalFactory::createOne(['createdBy' => $owner, 'owner' => $owner, 'dispatchArea' => $dispatchArea, 'state' => $state, 'name' => $prefix.' Own']);
        $foreignHospital = HospitalFactory::createOne(['createdBy' => $otherOwner, 'owner' => $otherOwner, 'dispatchArea' => $dispatchArea, 'state' => $state, 'name' => $prefix.' Foreign']);
        $this->seedLookupDependencies();

        $own = AllocationFactory::createOne(['hospital' => $ownHospital, 'import' => ImportFactory::createOne(['hospital' => $ownHospital]), 'age' => 30]);
        $foreign = AllocationFactory::createOne(['hospital' => $foreignHospital, 'import' => ImportFactory::createOne(['hospital' => $foreignHospital]), 'age' => 60]);

        return [$owner, $own->getPublicIdString(), $foreign->getPublicIdString()];
    }
}
