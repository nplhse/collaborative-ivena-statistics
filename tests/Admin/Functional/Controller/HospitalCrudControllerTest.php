<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalSize;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class HospitalCrudControllerTest extends WebTestCase
{
    use Factories;

    public function testHospitalIndexOmitsTimestampColumns(): void
    {
        $client = $this->createAdminClient();
        HospitalFactory::createOne(['name' => 'Klinikum Nord']);

        $crawler = $client->request(Request::METHOD_GET, '/admin/hospital');

        self::assertResponseIsSuccessful();
        $headers = $crawler->filter('table thead th')->each(static fn (Crawler $node): string => trim($node->text()));
        self::assertSame(
            ['Name', 'Owner', 'Participation'],
            array_values(array_intersect(['Name', 'Owner', 'Participation', 'Created', 'Updated'], $headers)),
        );
    }

    public function testHospitalDetailShowsAccessGrantsAndTheReminderActions(): void
    {
        $client = $this->createAdminClient();
        $hospital = $this->hospitalWithOwner();
        HospitalAccessGrantFactory::createOne(['hospital' => $hospital, 'user' => UserFactory::createOne(['username' => 'grant-member'])]);

        $client->request(Request::METHOD_GET, '/admin/hospital/'.$hospital->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Access grants');
        self::assertSelectorTextContains('body', 'grant-member');
        self::assertSelectorTextContains('body', $hospital->getCreatedAt()->format('d.m.Y H:i'));
        self::assertSelectorExists('a.action-sendMonthlyReminder');
        self::assertSelectorExists('a.action-reminderHistory');
    }

    public function testTheReminderConfirmationNamesTheHospitalAndTheOwnersUsernameWithoutADisplayName(): void
    {
        $client = $this->createAdminClient();
        $hospital = $this->hospitalWithOwner();

        $crawler = $client->request(Request::METHOD_GET, '/admin/hospital/'.$hospital->getId());

        self::assertSame(
            'Send the monthly data submission reminder for Klinikum Nord to hospital-owner now?',
            $crawler->filter('a.action-sendMonthlyReminder')->first()->attr('data-action-confirmation-message'),
        );
    }

    public function testSendingTheReminderMailsTheOwnerOnceAsAManualReminder(): void
    {
        $client = $this->createAdminClient();
        $hospital = $this->hospitalWithOwner();
        $link = (string) $client->request(Request::METHOD_GET, '/admin/hospital/'.$hospital->getId())
            ->filter('a.action-sendMonthlyReminder')->first()->attr('href');
        self::assertMatchesRegularExpression('/requestId=[0-9a-f-]{36}/', $link);

        $client->request(Request::METHOD_GET, $link);

        self::assertResponseRedirects();
        self::assertEmailCount(1);
        self::assertSame(1, (int) self::getContainer()->get(Connection::class)->fetchOne(
            "SELECT COUNT(*) FROM notification_deduplication WHERE deduplication_key LIKE 'engagement.monthly_reminder:%:manual:%'",
        ));
    }

    public function testDetailShowsTheClassificationInGermanForAGermanAdmin(): void
    {
        $client = $this->createAdminClient('de');
        $hospital = HospitalFactory::createOne([
            'location' => HospitalLocation::RURAL,
            'tier' => HospitalTier::FULL,
            'size' => HospitalSize::LARGE,
        ]);

        $crawler = $client->request(Request::METHOD_GET, '/admin/hospital/'.$hospital->getId());

        self::assertResponseIsSuccessful();
        $values = $crawler->filter('.field-value')->each(static fn (Crawler $node): string => trim($node->text()));
        self::assertSame(
            ['Ländlich', 'Umfassend', 'Groß'],
            array_values(array_intersect(['Ländlich', 'Umfassend', 'Groß', 'Rural'], $values)),
        );
    }

    public function testEditFormOffersGermanChoicesForAGermanAdmin(): void
    {
        $client = $this->createAdminClient('de');
        $hospital = HospitalFactory::createOne();

        $crawler = $client->request(Request::METHOD_GET, '/admin/hospital/'.$hospital->getId().'/edit');

        self::assertResponseIsSuccessful();
        $options = static fn (string $field): array => array_values(array_filter($crawler
            ->filter('select[name="Hospital['.$field.']"] option')
            ->each(static fn (Crawler $node): string => trim($node->text()))));
        self::assertSame(
            [['Städtisch', 'Gemischt', 'Ländlich'], ['Basis', 'Erweitert', 'Umfassend'], ['Klein', 'Mittel', 'Groß']],
            [$options('location'), $options('tier'), $options('size')],
        );
    }

    public function testEditFormStoresTheSelectedEnumCases(): void
    {
        $client = $this->createAdminClient();
        $hospital = HospitalFactory::createOne([
            'location' => HospitalLocation::URBAN,
            'tier' => HospitalTier::BASIC,
            'size' => HospitalSize::SMALL,
        ]);
        $form = $client->request(Request::METHOD_GET, '/admin/hospital/'.$hospital->getId().'/edit')
            ->selectButton('Save changes')->form();
        $form['Hospital[location]'] = 'Mixed';
        $form['Hospital[tier]'] = 'Extended';
        $form['Hospital[size]'] = 'Large';

        $client->submit($form);

        self::assertResponseRedirects();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $stored = $entityManager->find(Hospital::class, $hospital->getId());
        self::assertInstanceOf(Hospital::class, $stored);
        self::assertSame(
            [HospitalLocation::MIXED, HospitalTier::EXTENDED, HospitalSize::LARGE],
            [$stored->getLocation(), $stored->getTier(), $stored->getSize()],
        );
    }

    private function createAdminClient(string $locale = 'en'): KernelBrowser
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'hospital-admin', 'locale' => $locale]));

        return $client;
    }

    private function hospitalWithOwner(): Hospital
    {
        return HospitalFactory::createOne([
            'name' => 'Klinikum Nord',
            'isParticipating' => true,
            'owner' => UserFactory::createOne(['username' => 'hospital-owner', 'displayName' => null]),
        ]);
    }
}
