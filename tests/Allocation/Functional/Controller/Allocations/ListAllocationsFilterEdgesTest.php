<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Allocations;

use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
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

        AllocationFactory::createOne([
            'urgency' => AllocationUrgency::EMERGENCY,
            'hospital' => HospitalFactory::createOne(['owner' => $user]),
        ]);

        $client->loginUser($user);
        $crawler = $client->request(
            Request::METHOD_GET,
            sprintf('/explore/allocation?urgency=%d&limit=50', AllocationUrgency::EMERGENCY->value),
        );

        self::assertResponseIsSuccessful();
        $filterAlert = $crawler->filter('.alert.alert-info')->text();
        self::assertStringContainsString('Dringlichkeit: SK1 (Notfallversorgung)', $filterAlert);
        self::assertStringNotContainsString('allocation.urgency.', $filterAlert);

        $badge = $crawler->filter('tbody .badge [title="SK1 (Notfallversorgung)"]');
        self::assertSame('SK1', $badge->filter('[aria-hidden]')->text());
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

    /** PostgreSQL would refuse the query, so the list drops the value like any other invalid filter (#3156). */
    public function testAnIdAboveTheRangeOfTheDatabaseSetsNoFilter(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->seedDependencies();
        AllocationFactory::createOne();

        $crawler = $client->request(Request::METHOD_GET, '/explore/allocation?department=99999999999&infection=99999999999');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->extractAllocationIds($crawler));
    }
}
