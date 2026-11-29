<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\District;
use App\Allocation\Domain\Entity\DistrictGeometry;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Http\BkgDistrictBoundaryClient;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class DistrictCrudControllerTest extends WebTestCase
{
    use Factories;

    private int $httpCalls = 0;

    public function testTheNewFormStartsWithAnEmptyKey(): void
    {
        $client = $this->adminClient();

        $crawler = $client->request(Request::METHOD_GET, '/admin/district/new');

        self::assertResponseIsSuccessful();
        self::assertSame('', $crawler->filter('input[name="District[ags]"]')->attr('value') ?? '');
    }

    public function testAKeyWithoutFiveDigitsIsRejected(): void
    {
        $client = $this->adminClient();
        $crawler = $client->request(Request::METHOD_GET, '/admin/district/new');

        $client->submit($crawler->filter('form[name="District"]')->form(), ['District[ags]' => '641', 'District[name]' => 'Darmstadt']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'exactly five digits');
    }

    public function testCreatingADistrictStoresTheStateAndTheDispatchAreaAndCallsNoExternalService(): void
    {
        $client = $this->adminClient();
        $area = DispatchAreaFactory::createOne(['name' => 'Darmstadt']);
        $crawler = $client->request(Request::METHOD_GET, '/admin/district/new');

        $client->submit($crawler->filter('form[name="District"]')->form(), ['District[ags]' => '06411', 'District[name]' => 'Darmstadt', 'District[dispatchArea]' => (string) $area->getId()]);

        self::assertResponseRedirects();
        $district = $this->em()->getRepository(District::class)->findOneBy(['ags' => '06411']);
        self::assertInstanceOf(District::class, $district);
        self::assertSame(['06', $area->getId(), 0], [$district->getStateCode(), $district->getDispatchArea()?->getId(), $this->httpCalls]);
    }

    public function testADuplicateKeyIsRejected(): void
    {
        $client = $this->adminClient();
        $this->em()->persist(new District('06411', 'Darmstadt'));
        $this->em()->flush();

        $crawler = $client->request(Request::METHOD_GET, '/admin/district/new');
        $client->submit($crawler->filter('form[name="District"]')->form(), ['District[ags]' => '06411', 'District[name]' => 'Duplicate']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'already exists');
    }

    public function testTheDetailShowsAMissingBoundaryWithoutCallingTheService(): void
    {
        $client = $this->adminClient();
        $district = $this->district();

        $client->request(Request::METHOD_GET, '/admin/district/'.$district->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Missing');
        self::assertSame(0, $this->httpCalls);
    }

    public function testFetchingAMissingBoundaryStoresTheBkgGeometry(): void
    {
        $client = $this->adminClient();
        $district = $this->district();
        $url = $this->fetchUrl($client, $district);

        $client->request(Request::METHOD_POST, $url);

        self::assertResponseRedirects();
        self::assertSame(1, $this->httpCalls);
        $this->em()->clear();
        self::assertSame('bkg', $this->em()->find(DistrictGeometry::class, $district->getId())?->getGeometryProvider());
    }

    public function testAfterTheFetchTheDetailShowsTheBoundaryWithItsSourceAndNoFetchButton(): void
    {
        $client = $this->adminClient();
        $client->request(Request::METHOD_POST, $this->fetchUrl($client, $this->district()));

        $crawler = $client->followRedirect();

        self::assertSelectorTextContains('body', 'Available');
        self::assertSelectorTextContains('body', '© BKG');
        self::assertCount(0, $crawler->filter('form[action*="fetch-boundary"]'));
    }

    public function testAnInvalidTokenStartsNoFetch(): void
    {
        $client = $this->adminClient();
        $url = (string) preg_replace('/token=[^&]+/', 'token=wrong', $this->fetchUrl($client, $this->district()));

        $client->request(Request::METHOD_POST, $url);

        self::assertResponseRedirects();
        self::assertSame(0, $this->httpCalls);
    }

    public function testAFetchThatCannotStartIsReported(): void
    {
        $client = $this->adminClient();
        $url = $this->fetchUrl($client, $this->district());
        $client->request(Request::METHOD_POST, $url);

        $client->request(Request::METHOD_POST, $url);

        self::assertResponseRedirects();
        self::assertSame(1, $this->httpCalls);
    }

    public function testTheDispatchAreaFormOffersOnlyFreeDistricts(): void
    {
        $client = $this->adminClient();
        $area = $this->dispatchAreaWithAFreeAndATakenDistrict();

        $crawler = $client->request(Request::METHOD_GET, '/admin/dispatch-area/'.$area->getId().'/edit');

        self::assertResponseIsSuccessful();
        $options = $crawler->filter('select[name="DispatchArea[districts][]"] option')->each(static fn (Crawler $option): string => trim($option->text()));
        self::assertSame(['06611 Kassel'], array_values(array_intersect(['06611 Kassel', '06631 Fulda'], $options)));
    }

    public function testSavingTheDispatchAreaFormAssignsTheSelectedDistrict(): void
    {
        $client = $this->adminClient();
        $area = $this->dispatchAreaWithAFreeAndATakenDistrict();
        $free = $this->em()->getRepository(District::class)->findOneBy(['ags' => '06611']);
        self::assertInstanceOf(District::class, $free);
        $crawler = $client->request(Request::METHOD_GET, '/admin/dispatch-area/'.$area->getId().'/edit');

        $client->submit($crawler->filter('form[name="DispatchArea"]')->form(), ['DispatchArea[districts]' => [(string) $free->getId()]]);

        self::assertResponseRedirects();
        $this->em()->clear();
        $stored = $this->em()->find(District::class, $free->getId());
        self::assertInstanceOf(DispatchArea::class, $stored?->getDispatchArea());
        self::assertSame($area->getId(), $stored->getDispatchArea()->getId());
    }

    public function testTheDispatchAreaDetailListsItsDistrictsAndTheMissingBoundaries(): void
    {
        $client = $this->adminClient();
        $area = DispatchAreaFactory::createOne(['name' => 'Kassel']);
        $this->em()->persist(new District('06611', 'Kassel')->setDispatchArea($area));
        $this->em()->flush();

        $client->request(Request::METHOD_GET, '/admin/dispatch-area/'.$area->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', '06611 Kassel');
        self::assertSelectorTextContains('body', '1 boundary missing');
    }

    public function testNonAdminsCannotOpenTheDistrictAdmin(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['username' => 'plain-user']);
        \assert($user instanceof User);
        $client->loginUser($user);

        $client->request(Request::METHOD_GET, '/admin/district');

        self::assertResponseStatusCodeSame(403);
    }

    private function adminClient(): KernelBrowser
    {
        $client = self::createClient();
        $client->disableReboot();
        $http = new MockHttpClient(function (): MockResponse {
            ++$this->httpCalls;

            return new MockResponse((string) json_encode(['features' => [[
                'properties' => ['ags' => '06411', 'bez' => 'Kreisfreie Stadt'],
                'geometry' => ['type' => 'Polygon', 'coordinates' => [[[8.6, 49.9], [8.7, 49.9], [8.7, 50.0], [8.6, 49.9]]]],
            ]]]));
        });
        self::getContainer()->set(BkgDistrictBoundaryClient::class, new BkgDistrictBoundaryClient($http, new NullLogger(), new MockClock('2026-11-29 10:00:00 UTC')));

        $admin = UserFactory::new()->asAdmin()->create(['username' => 'district-admin']);
        $client->loginUser($admin);

        return $client;
    }

    private function district(): District
    {
        $district = new District('06411', 'Darmstadt');
        $this->em()->persist($district);
        $this->em()->flush();

        return $district;
    }

    private function fetchUrl(KernelBrowser $client, District $district): string
    {
        return (string) $client->request(Request::METHOD_GET, '/admin/district/'.$district->getId())
            ->filter('form[action*="fetch-boundary"]')->attr('action');
    }

    private function dispatchAreaWithAFreeAndATakenDistrict(): DispatchArea
    {
        $area = DispatchAreaFactory::createOne(['name' => 'Kassel']);
        $this->em()->persist(new District('06611', 'Kassel'));
        $this->em()->persist(new District('06631', 'Fulda')->setDispatchArea(DispatchAreaFactory::createOne(['name' => 'Fulda'])));
        $this->em()->flush();

        return $area;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
