<?php

declare(strict_types=1);

namespace App\Tests\Analytics\Functional\Command;

use App\Analytics\Domain\Entity\AnalyticsRequest;
use App\Analytics\Domain\Enum\BrowserFamily;
use App\Analytics\Domain\Enum\DeviceType;
use App\Analytics\Domain\Enum\FeatureArea;
use App\Analytics\Infrastructure\Repository\AnalyticsRequestRepository;
use App\Analytics\UI\Console\Command\AnalyticsClassifyAccessesCommand;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Option and output of the command; the classification itself is tested in AnalyticsAccessBackfillServiceTest.
 */
final class AnalyticsClassifyAccessesCommandTest extends DatabaseKernelTestCase
{
    #[DataProvider('provideModes')]
    public function testReportsTheClassifiedRequests(bool $apply, string $message): void
    {
        self::bootKernel();
        $this->saveRequest(200);
        $this->saveRequest(404);
        $tester = new CommandTester(self::getContainer()->get(AnalyticsClassifyAccessesCommand::class));

        $tester->execute(['--apply' => $apply]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString($message, (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    /**
     * @return iterable<string, array{0: bool, 1: string}>
     */
    public static function provideModes(): iterable
    {
        yield 'preview by default' => [false, 'Would classify 2 unclassified request(s); 1 of them count as accesses.'];
        yield 'apply' => [true, 'Classified 2 unclassified request(s); 1 of them count as accesses.'];
    }

    private function saveRequest(int $status): void
    {
        self::getContainer()->get(AnalyticsRequestRepository::class)->save(new AnalyticsRequest(
            occurredAt: new \DateTimeImmutable('2026-11-17 09:00:00', new \DateTimeZone('Europe/Berlin')),
            routeName: 'app_page_show',
            featureArea: FeatureArea::Pages,
            httpStatus: $status,
            isAuthenticated: false,
            userRole: null,
            analyticsUserKey: null,
            visitorKey: null,
            sessionKey: null,
            browserFamily: BrowserFamily::Firefox,
            deviceType: DeviceType::Desktop,
        ));
    }
}
