<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Twig;

use App\Shared\Application\Navigation\Menu\NavigationBuilder;
use App\Shared\UI\Twig\NavigationSnapshotExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Twig\Environment;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The stored copy of the public navigation for the error pages (#1684): built as for a visitor who is not signed in,
 * renewed at most once an hour, read without the database.
 */
#[ResetDatabase]
final class NavigationSnapshotExtensionTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        self::getContainer()->get('cache.app')->clear();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function menuNames(): iterable
    {
        yield 'primary' => ['primary'];
        yield 'footer' => ['footer'];
        yield 'unknown menu' => ['unknown'];
    }

    #[DataProvider('menuNames')]
    public function testNothingIsStoredBeforeANormalPageRenewedIt(string $menu): void
    {
        $snapshot = $this->extension()->snapshot($menu, 'en');

        self::assertNull($snapshot);
    }

    public function testThePrimaryCopyHoldsOnlyThePublicLinks(): void
    {
        $this->extension()->refresh($this->twig(), 'en');

        $primary = (string) $this->extension()->snapshot('primary', 'en');

        self::assertStringContainsString('data-testid="nav-blog"', $primary);
        self::assertStringNotContainsString('data-testid="nav-statistics"', $primary, 'only for signed-in users');
    }

    public function testThePrimaryCopyMarksNoEntryActive(): void
    {
        $this->extension()->refresh($this->twig(), 'en');

        $primary = (string) $this->extension()->snapshot('primary', 'en');

        self::assertStringNotContainsString('active', $primary);
    }

    public function testTheFooterCopyHoldsOnlyThePublicLinks(): void
    {
        $this->extension()->refresh($this->twig(), 'en');

        $footer = (string) $this->extension()->snapshot('footer', 'en');

        self::assertStringContainsString('data-testid="footer-nav-sitemap"', $footer);
        self::assertStringNotContainsString('data-testid="footer-nav-glossary"', $footer, 'only for participants');
    }

    public function testTheCopyIsKeptPerLanguage(): void
    {
        $this->extension()->refresh($this->twig(), 'en');

        $snapshot = $this->extension()->snapshot('primary', 'de');

        self::assertNull($snapshot);
    }

    public function testTheFirstRefreshStoresTheCopy(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-11-27 10:00:00'));

        $this->extension()->refresh($this->twig(), 'en');

        self::assertSame(strtotime('2026-11-27 10:00:00'), $this->storedAt('primary'));
    }

    public function testACopyYoungerThanAnHourIsKept(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-11-27 10:00:00'));
        $this->extension()->refresh($this->twig(), 'en');
        self::mockTime(new \DateTimeImmutable('2026-11-27 10:59:59'));

        $this->extension()->refresh($this->twig(), 'en');

        self::assertSame(strtotime('2026-11-27 10:00:00'), $this->storedAt('primary'));
    }

    public function testACopyAnHourOldIsRenewed(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-11-27 10:00:00'));
        $this->extension()->refresh($this->twig(), 'en');
        self::mockTime(new \DateTimeImmutable('2026-11-27 11:00:00'));

        $this->extension()->refresh($this->twig(), 'en');

        self::assertSame(strtotime('2026-11-27 11:00:00'), $this->storedAt('primary'));
        self::assertSame(strtotime('2026-11-27 11:00:00'), $this->storedAt('footer'));
    }

    public function testABrokenCacheNeitherBreaksANormalPageNorTheErrorPage(): void
    {
        $cache = $this->createStub(CacheItemPoolInterface::class);
        $cache->method('getItem')->willThrowException(new \RuntimeException('The cache directory is not writable.'));
        $logger = new BufferingLogger();
        $extension = new NavigationSnapshotExtension(
            self::getContainer()->get(NavigationBuilder::class),
            $cache,
            self::getContainer()->get(ClockInterface::class),
            $logger,
        );

        self::assertSame('', $extension->refresh($this->twig(), 'en'));
        self::assertNull($extension->snapshot('footer', 'en'));
        self::assertCount(3, $logger->cleanLogs(), 'two menus not renewed, one not read');
    }

    private function storedAt(string $menu): ?int
    {
        $stored = self::getContainer()->get('cache.app')->getItem('navigation_snapshot.'.$menu.'.en')->get();

        return \is_array($stored) && \is_int($stored['at'] ?? null) ? $stored['at'] : null;
    }

    private function extension(): NavigationSnapshotExtension
    {
        return self::getContainer()->get(NavigationSnapshotExtension::class);
    }

    private function twig(): Environment
    {
        return self::getContainer()->get('twig');
    }
}
