<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Domain\Entity;

use App\Shared\Domain\Entity\CookieConsent;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CookieConsentTest extends TestCase
{
    public function testNewConsentHasEssentialOnlyAndNoDecisionTimestamp(): void
    {
        $consent = new CookieConsent('abc123');

        self::assertSame('abc123', $consent->getSubjectId());
        self::assertNull($consent->getDecidedAt());
        self::assertSame(
            ['essential' => true, 'analytics' => false, 'performance' => false],
            $consent->getPreferences(),
        );
        self::assertSame(CookieConsent::CURRENT_VERSION, $consent->getConsentVersion());
    }

    public function testSetConsentsRecordsTheDecisionTime(): void
    {
        $consent = new CookieConsent('subj');

        $consent->setConsents(true);

        self::assertInstanceOf(\DateTimeImmutable::class, $consent->getDecidedAt());
    }

    /**
     * @param array{essential: bool, analytics: bool, performance: bool} $expected
     */
    #[DataProvider('consentChoices')]
    public function testSetConsentsRecordsThePreferences(bool $analytics, bool $performance, array $expected): void
    {
        $consent = new CookieConsent('subj');

        $consent->setConsents($analytics, $performance);

        self::assertSame($expected, $consent->getPreferences());
    }

    /**
     * @return iterable<string, array{bool, bool, array{essential: bool, analytics: bool, performance: bool}}>
     */
    public static function consentChoices(): iterable
    {
        yield 'analytics only' => [true, false, ['essential' => true, 'analytics' => true, 'performance' => false]];
        yield 'analytics and performance' => [true, true, ['essential' => true, 'analytics' => true, 'performance' => true]];
        yield 'essential only' => [false, false, ['essential' => true, 'analytics' => false, 'performance' => false]];
    }

    public function testALaterDecisionReplacesTheEarlierOne(): void
    {
        $consent = new CookieConsent('subj');
        $consent->setConsents(true, true);

        $consent->setConsents(false);

        self::assertSame(
            ['essential' => true, 'analytics' => false, 'performance' => false],
            $consent->getPreferences(),
        );
    }

    public function testPerformanceNeedsAnalytics(): void
    {
        $consent = new CookieConsent('subj');

        $consent->setConsents(false, true);

        self::assertFalse($consent->getPreferences()['performance']);
    }

    /**
     * @param array<string, bool>                                        $storedPreferences
     * @param array{essential: bool, analytics: bool, performance: bool} $expected
     */
    #[DataProvider('legacyRows')]
    public function testMissingKeysOfOlderRowsCountAsNotGiven(array $storedPreferences, array $expected): void
    {
        $consent = new CookieConsent('legacy');
        new \ReflectionProperty(CookieConsent::class, 'preferences')->setValue($consent, $storedPreferences);

        $preferences = $consent->getPreferences();

        self::assertSame($expected, $preferences);
    }

    /**
     * @return iterable<string, array{array<string, bool>, array{essential: bool, analytics: bool, performance: bool}}>
     */
    public static function legacyRows(): iterable
    {
        yield 'without performance key' => [['essential' => true, 'analytics' => true], ['essential' => true, 'analytics' => true, 'performance' => false]];
        yield 'without analytics key' => [['essential' => true, 'monitoring' => true], ['essential' => true, 'analytics' => false, 'performance' => false]];
    }

    public function testSetUserIsFluent(): void
    {
        $user = new User();
        $user->setUsername('u');
        $user->setEmail('u@example.test');
        $user->setPassword('x');

        $consent = new CookieConsent('s');

        self::assertSame($consent, $consent->setUser($user));
        self::assertSame($user, $consent->getUser());
    }
}
