<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Functional\DataCatalog;

use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The encounter object of the Explore data catalog (#1415) is shown only to users who may see cases
 * of any hospital (EncounterAttribute::VIEW_CASES_IN_ANY_HOSPITAL).
 *
 * Moved/covered: the variable count "8 variables", the code label "female" and the unit "years" →
 * tests/Encounter/Integration/Application/DataCatalog/EncounterDataCatalogContributorTest (count, code label
 * key, range unit); the pages only check that the object, its codes, its range and its reference are shown.
 */
#[ResetDatabase]
final class EncounterDataCatalogTest extends WebTestCase
{
    use Factories;

    public function testParticipantWithoutEncounterAccessDoesNotSeeTheEncounterObjectInTheList(): void
    {
        $client = self::createClient();
        $client->loginUser($this->participant());

        $client->request(Request::METHOD_GET, '/help/data-catalog');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-object-key="allocation"]');
        self::assertSelectorNotExists('[data-object-key="encounter"]');
    }

    public function testParticipantWithoutEncounterAccessDoesNotFindTheEncounterPage(): void
    {
        $client = self::createClient();
        $client->loginUser($this->participant());

        $client->request(Request::METHOD_GET, '/help/data-catalog/encounter');

        self::assertResponseStatusCodeSame(404);
    }

    public function testUserWithEncounterAccessSeesTheEncounterObjectInTheList(): void
    {
        $client = self::createClient();
        $client->loginUser($this->encounterUser());

        $client->request(Request::METHOD_GET, '/help/data-catalog');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-object-key="encounter"]');
    }

    public function testUserWithEncounterAccessSeesTheEncounterPage(): void
    {
        $client = self::createClient();
        $client->loginUser($this->encounterUser());

        $client->request(Request::METHOD_GET, '/help/data-catalog/encounter');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#encounter-sex [data-testid="data-catalog-codes"]');
        self::assertSelectorExists('#encounter-age [data-testid="data-catalog-range"]');
        self::assertSelectorExists('#encounter-allocation a[href="/help/data-catalog/allocation"]');
        self::assertSelectorTextNotContains('body', 'data_catalog.');
    }

    private function participant(): User
    {
        return UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
    }

    private function encounterUser(): User
    {
        return UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_ADMIN', 'ROLE_PARTICIPANT', 'ROLE_ENCOUNTER_BETA']]);
    }
}
