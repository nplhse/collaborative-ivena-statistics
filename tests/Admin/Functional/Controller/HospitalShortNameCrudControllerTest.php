<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Allocation\Domain\Entity\HospitalShortName;
use App\Allocation\Domain\Entity\HospitalShortNameSighting;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * IVENA short names in the admin area (#2646), with invented names.
 */
#[ResetDatabase]
final class HospitalShortNameCrudControllerTest extends WebTestCase
{
    use Factories;

    public function testUnassignedFilterListsOnlyUnassignedNames(): void
    {
        $client = self::createClient();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new HospitalShortName('KH Nord', HospitalFactory::createOne(['name' => 'Klinikum Nord'])));
        $entityManager->persist(new HospitalShortName('KKH Süd'));
        $entityManager->flush();
        $client->loginUser(UserFactory::new()->asAdmin()->create());

        $client->request(Request::METHOD_GET, '/admin/hospital-short-name', ['filters' => ['hospital' => 'null']]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'KKH Süd');
        self::assertSelectorTextNotContains('table', 'KH Nord');
    }

    public function testAdminAddsANameAndADuplicateSpellingIsRefused(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create());
        $crawler = $client->request(Request::METHOD_GET, '/admin/hospital-short-name/new');
        $client->submit($crawler->selectButton('Create')->form(['HospitalShortName[name]' => 'KH Nord']));
        $client->followRedirect();

        $crawler = $client->request(Request::METHOD_GET, '/admin/hospital-short-name/new');
        $client->submit($crawler->selectButton('Create')->form(['HospitalShortName[name]' => '  kh   NORD ']));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.invalid-feedback, .form-error-message', 'already exists');
        self::assertSame(1, self::getContainer()->get(EntityManagerInterface::class)->getRepository(HospitalShortName::class)->count([]));
    }

    public function testDetailShowsWhereTheNameWasFoundAndEditRenamesIt(): void
    {
        $client = self::createClient();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $nord = HospitalFactory::createOne(['name' => 'Klinikum Nord <b>']);
        $shortName = new HospitalShortName('KH Nord', $nord);
        $entityManager->persist($shortName);
        $entityManager->persist(new HospitalShortNameSighting($shortName, $nord, 2, 120));
        $entityManager->flush();
        $client->loginUser(UserFactory::new()->asAdmin()->create());

        $client->request(Request::METHOD_GET, '/admin/hospital-short-name/'.$shortName->getId());
        self::assertResponseIsSuccessful();
        // The hospital name is escaped, not rendered as markup.
        self::assertStringContainsString('Klinikum Nord &lt;b&gt;: 120 rows', (string) $client->getResponse()->getContent());

        $crawler = $client->request(Request::METHOD_GET, '/admin/hospital-short-name/'.$shortName->getId().'/edit');
        $client->submit($crawler->selectButton('Save changes')->form(['HospitalShortName[name]' => 'KH  Nord-Ost']));
        self::assertResponseRedirects();

        $entityManager->clear();
        $renamed = $entityManager->getRepository(HospitalShortName::class)->find($shortName->getId());
        self::assertSame(['KH  Nord-Ost', 'kh nord-ost'], [$renamed?->getName(), $renamed?->getNormalizedName()]);
    }
}
