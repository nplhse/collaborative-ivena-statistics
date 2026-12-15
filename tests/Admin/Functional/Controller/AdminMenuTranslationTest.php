<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class AdminMenuTranslationTest extends WebTestCase
{
    use Factories;

    private const array ENGLISH_ONLY_LABELS = [
        'Back to frontend',
        'Management',
        'Permissions',
        'Pages & help',
        'Allocations',
        'Assignments',
        'Dispatch Areas',
        'Indication Normalized',
        'MCI Cases',
        'Secondary Transports',
        'Specialities',
        'Import Rejects',
        'Import batch runs',
        'Import batch items',
        'Explorer views',
        'Cookie consents',
        'Configuration',
        'Failed messages',
        'Import reminders',
    ];

    private const array GERMAN_LABELS = [
        'Zurück zur Anwendung',
        'Verwaltung',
        'Berechtigungen',
        'Seiten & Hilfe',
        'Zuweisungen',
        'Zuweisungstypen',
        'Leitstellenbereiche',
        'MANV-Fälle',
        'Fachrichtungen',
        'Abgelehnte Importzeilen',
        'Stapelläufe',
        'Stapelpositionen',
        'Explorer-Ansichten',
        'Inhalte',
        'Fehlgeschlagene Nachrichten',
        'Erinnerungen an Datenimport',
        'Überwachung',
        'Konfiguration',
    ];

    public function testMenuIsGermanForAGermanAdmin(): void
    {
        $menu = $this->menuText('de');

        self::assertSame(
            [self::GERMAN_LABELS, []],
            [$this->labelsIn($menu, self::GERMAN_LABELS), $this->labelsIn($menu, self::ENGLISH_ONLY_LABELS)],
        );
    }

    public function testMenuStaysEnglishForAnEnglishAdmin(): void
    {
        self::assertSame(self::ENGLISH_ONLY_LABELS, $this->labelsIn($this->menuText('en'), self::ENGLISH_ONLY_LABELS));
    }

    /**
     * @param list<string> $labels
     *
     * @return list<string>
     */
    private function labelsIn(string $menu, array $labels): array
    {
        return array_values(array_filter($labels, static fn (string $label): bool => str_contains($menu, $label)));
    }

    private function menuText(string $locale): string
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'menu-admin', 'locale' => $locale]));

        $crawler = $client->request(Request::METHOD_GET, '/admin');
        self::assertResponseIsSuccessful();

        $menu = $crawler->filter('#main-menu');
        self::assertCount(1, $menu);

        return $menu->text();
    }
}
