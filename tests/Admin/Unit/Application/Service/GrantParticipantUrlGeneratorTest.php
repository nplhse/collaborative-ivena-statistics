<?php

declare(strict_types=1);

namespace App\Tests\Admin\Unit\Application\Service;

use App\Admin\Application\Service\GrantParticipantUrlGenerator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The signed link in the "new user" mail that grants the participant role. That the controller accepts and rejects it
 * is tested in GrantParticipantControllerTest.
 */
final class GrantParticipantUrlGeneratorTest extends TestCase
{
    private const string SECRET = 'test-secret';

    public function testTheLinkPointsToTheUserAndExpiresAfterSevenDays(): void
    {
        $url = $this->generator(new MockClock('2026-11-29 10:00:00 UTC'))->generate(42);

        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        self::assertSame(
            ['https://ivena.test/admin/users/42/grant-participant', (string) new \DateTimeImmutable('2026-12-06 10:00:00 UTC')->getTimestamp()],
            [strtok($url, '?'), $query['_expiration'] ?? null],
        );
    }

    public function testTheLinkIsSigned(): void
    {
        $clock = new MockClock('2026-11-29 10:00:00 UTC');
        $url = $this->generator($clock)->generate(42);

        self::assertTrue(new UriSigner(self::SECRET, clock: $clock)->check($url));
    }

    private function generator(MockClock $clock): GrantParticipantUrlGenerator
    {
        $routes = new RouteCollection();
        $routes->add('app_admin_dashboard_user_grant_participant', new Route('/admin/users/{id}/grant-participant'));

        return new GrantParticipantUrlGenerator(
            new UrlGenerator($routes, new RequestContext(host: 'ivena.test', scheme: 'https')),
            new UriSigner(self::SECRET),
            $clock,
        );
    }
}
