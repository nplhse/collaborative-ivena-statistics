<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Allocations;

use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\HttpFoundation\Request;

final class ListAllocationsFilterEdgesTest extends ListAllocationsControllerTestCase
{
    public function testUrgencyFilterBadgeIsTranslatedForGermanLocale(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne([
            'username' => 'allocation-filter-de',
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
            'locale' => 'de',
        ]);
        $this->seedDependencies();

        AllocationFactory::createOne(['urgency' => AllocationUrgency::EMERGENCY]);

        $client->loginUser($user);
        $crawler = $client->request(
            Request::METHOD_GET,
            sprintf('/explore/allocation?urgency=%d&limit=50', AllocationUrgency::EMERGENCY->value),
        );

        self::assertResponseIsSuccessful();
        $filterAlert = $crawler->filter('.alert.alert-info')->text();
        self::assertStringContainsString('Dringlichkeit: Notfallversorgung', $filterAlert);
        self::assertStringNotContainsString('allocation.urgency.', $filterAlert);
    }

    public function testSecondaryIndicationSelectKeepsSelectedCatalogIdThatIsNotInOccurrenceList(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->seedDependencies();

        $unusedIndication = IndicationNormalizedFactory::createOne([
            'name' => 'Catalog Only Secondary',
            'code' => 5104,
        ]);

        $crawler = $client->request(
            Request::METHOD_GET,
            sprintf('/explore/allocation?secondaryIndication=%d&limit=50', $unusedIndication->getId()),
        );

        self::assertResponseIsSuccessful();
        self::assertSelectorExists(sprintf(
            'select[name="secondaryIndication"] option[value="%d"][selected]',
            $unusedIndication->getId(),
        ));
        self::assertSame([], $this->extractAllocationIds($crawler));
    }

    public function testSortByAgeOrdersAllocationsAscending(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->seedDependencies();

        $older = AllocationFactory::createOne(['age' => 72]);
        $younger = AllocationFactory::createOne(['age' => 19]);
        AllocationFactory::createOne(['age' => 45]);

        $crawler = $client->request(
            Request::METHOD_GET,
            '/explore/allocation?sortBy=age&orderBy=asc&limit=50',
        );

        self::assertResponseIsSuccessful();
        $ids = $this->extractAllocationIds($crawler);
        self::assertSame($younger->getPublicIdString(), $ids[0] ?? null);
        self::assertSame($older->getPublicIdString(), $ids[\count($ids) - 1] ?? null);
    }
}
