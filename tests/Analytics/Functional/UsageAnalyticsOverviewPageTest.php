<?php

declare(strict_types=1);

namespace App\Tests\Analytics\Functional;

use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class UsageAnalyticsOverviewPageTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    private const string PATH = '/admin/operations/usage-analytics/overview';

    /**
     * Wiring of every overview section; the numbers themselves are tested in AnalyticsReportingQueryTest and
     * AnalyticsRequestRepositoryTest.
     */
    public function testShowsEverySectionWithFormattedTileNumbersForAGermanAdmin(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-11-10 12:00:00', new \DateTimeZone('Europe/Berlin')));
        $client = self::createClient();
        // 1234 raw requests today, anonymous and without session: they count for today and the last 7 days.
        self::getContainer()->get(Connection::class)->executeStatement(<<<'SQL'
            INSERT INTO analytics_request (occurred_at, route_name, feature_area, http_status, is_authenticated, browser_family, device_type)
            SELECT '2026-11-10 10:00:00', 'app_default', 'home', 200, false, 'Other', 'Desktop'
            FROM generate_series(1, 1234)
            SQL);
        $client->loginUser(UserFactory::new()->asAdmin()->create(['locale' => 'de']));

        $crawler = $client->request(Request::METHOD_GET, self::PATH);

        self::assertResponseIsSuccessful();
        $tiles = $crawler->filter('.card-body')->each(static fn ($node): string => trim((string) preg_replace('/\s+/', ' ', $node->text())));
        self::assertContains('Anfragen heute 1.234', $tiles);
        self::assertContains('Anfragen (7 Tage) 1.234', $tiles);
        self::assertContains('DAU / WAU / MAU 0 / 0 / 0', $tiles);
        self::assertContains('Sitzungen (7 Tage) 0', $tiles);
        self::assertStringNotContainsString('Requests today', $crawler->text());
        $cells = $crawler->filter('tbody td')->each(static fn ($node): string => trim($node->text()));
        self::assertSame(['home', '1.234', "100,0\u{a0}%", 'app_default', '1.234'], $cells, 'feature areas, top routes');
        self::assertSame(['0', '1.234', '1.234'], $crawler->filter('dd')->each(static fn ($node): string => trim($node->text())), 'signed in, anonymous, 30 days');
    }

    /**
     * #2000: the feature-area shares follow the locale and always show one decimal. 787, 150 and 63 of 1000 requests
     * are 78.7 %, 15.0 % and 6.3 %.
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function shareFormats(): iterable
    {
        yield 'German' => ['de', ["78,7\u{a0}%", "15,0\u{a0}%", "6,3\u{a0}%"]];
        yield 'English' => ['en', ['78.7%', '15.0%', '6.3%']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('shareFormats')]
    public function testFormatsTheFeatureAreaSharesPerLocale(string $locale, array $expected): void
    {
        self::mockTime(new \DateTimeImmutable('2026-11-10 12:00:00', new \DateTimeZone('Europe/Berlin')));
        $client = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(<<<'SQL'
            INSERT INTO analytics_request (occurred_at, route_name, feature_area, http_status, is_authenticated, browser_family, device_type)
            SELECT '2026-11-10 10:00:00', 'app_default', area, 200, false, 'Other', 'Desktop'
            FROM (VALUES ('home', 787), ('statistics', 150), ('import', 63)) AS areas (area, requests), generate_series(1, requests)
            SQL);
        $client->loginUser(UserFactory::new()->asAdmin()->create(['locale' => $locale]));

        $crawler = $client->request(Request::METHOD_GET, self::PATH);

        self::assertResponseIsSuccessful();
        $shares = $crawler->filter('table')->first()->filter('tbody td:nth-child(3)')->each(static fn ($node): string => trim($node->text()));
        self::assertSame($expected, $shares);
    }
}
