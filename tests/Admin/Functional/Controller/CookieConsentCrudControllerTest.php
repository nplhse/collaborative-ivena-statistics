<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Shared\Domain\Entity\CookieConsent;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class CookieConsentCrudControllerTest extends WebTestCase
{
    use Factories;

    public function testAPlainUserIsForbidden(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['username' => 'cookie-regular']));

        $client->request(Request::METHOD_GET, '/admin/cookie-consent');

        self::assertResponseStatusCodeSame(403);
    }

    public function testTheIndexLeavesTheVersionAndTheUpdateTimeOut(): void
    {
        $client = self::createClient();
        $admin = UserFactory::new()->asAdmin()->create(['username' => 'cookie-admin']);
        $this->consent('subject-index', $admin);
        $client->loginUser($admin);

        $crawler = $client->request(Request::METHOD_GET, '/admin/cookie-consent');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Cookie consents');
        $headers = $crawler->filter('table thead th')->each(static fn (Crawler $node): string => trim($node->text()));
        self::assertSame(
            ['Subject ID', 'User', 'Mode', 'Decided at'],
            array_values(array_intersect(['Subject ID', 'User', 'Mode', 'Decided at', 'Version', 'Updated at'], $headers)),
        );
    }

    public function testTheDetailShowsTheVersionAndTheUpdateTime(): void
    {
        $client = self::createClient();
        $admin = UserFactory::new()->asAdmin()->create(['username' => 'cookie-admin']);
        $consent = $this->consent('subject-detail', $admin);
        $client->loginUser($admin);

        $crawler = $client->request(Request::METHOD_GET, '/admin/cookie-consent/'.$consent->getId());

        self::assertResponseIsSuccessful();
        $text = $crawler->text();
        self::assertSame(
            ['subject-detail', 'Version', CookieConsent::CURRENT_VERSION, 'Updated at'],
            array_values(array_filter(['subject-detail', 'Version', CookieConsent::CURRENT_VERSION, 'Updated at'], static fn (string $needle): bool => str_contains($text, $needle))),
        );
    }

    private function consent(string $subjectId, User $user): CookieConsent
    {
        $consent = new CookieConsent($subjectId);
        $consent->setUser($user);
        $consent->setConsents(true);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($consent);
        $entityManager->flush();

        return $consent;
    }
}
