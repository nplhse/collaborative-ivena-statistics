<?php

declare(strict_types=1);

namespace App\Tests\User\Unit\Infrastructure\Security\TwoFactor;

use App\User\Domain\Entity\User;
use App\User\Domain\Enum\TwoFactorUnavailableReason;
use App\User\Domain\Security\UserRole;
use App\User\Infrastructure\Security\TwoFactor\TwoFactorAvailability;
use App\User\Infrastructure\Security\TwoFactor\TwoFactorSecretCipher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(TwoFactorAvailability::class)]
final class TwoFactorAvailabilityTest extends TestCase
{
    private const string KEY = '000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f';

    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function availability(): iterable
    {
        // key, demo mode => available
        yield 'valid key' => [self::KEY, false, true];
        yield 'no key' => ['', false, false];
        yield 'invalid key' => ['0011', false, false];
        // Demo accounts are shared (ADR 023), so nobody may bind them to a device.
        yield 'demo mode hides the feature' => [self::KEY, true, false];
    }

    #[DataProvider('availability')]
    public function testIsAvailableOnlyWithAValidKeyOutsideTheDemo(string $key, bool $demoMode, bool $available): void
    {
        $availability = new TwoFactorAvailability(new TwoFactorSecretCipher($key), $demoMode);

        $isAvailable = $availability->isAvailable();

        self::assertSame($available, $isAvailable);
    }

    public function testIsNotAvailableWithoutTheSodiumExtension(): void
    {
        $availability = new TwoFactorAvailability(new TwoFactorSecretCipher(self::KEY, false), false);

        $isAvailable = $availability->isAvailable();

        self::assertFalse($isAvailable);
    }

    /**
     * @return iterable<string, array{string, bool, bool, ?TwoFactorUnavailableReason}>
     */
    public static function unavailableReasons(): iterable
    {
        // key, sodium, demo mode => reason
        yield 'available' => [self::KEY, true, false, null];
        yield 'no key' => ['', true, false, TwoFactorUnavailableReason::MissingKey];
        yield 'invalid key' => ['0011', true, false, TwoFactorUnavailableReason::MissingKey];
        yield 'no sodium' => [self::KEY, false, false, TwoFactorUnavailableReason::MissingSodium];
        // The demo comes first: a missing key there is not the reason the feature is off.
        yield 'demo mode without a key' => ['', true, true, TwoFactorUnavailableReason::DemoMode];
    }

    #[DataProvider('unavailableReasons')]
    public function testNamesWhyTheFeatureIsNotAvailable(string $key, bool $sodium, bool $demoMode, ?TwoFactorUnavailableReason $reason): void
    {
        $availability = new TwoFactorAvailability(new TwoFactorSecretCipher($key, $sodium), $demoMode);

        self::assertSame($reason, $availability->unavailableReason());
    }

    public function testReportsTheConfiguredObligationEvenWithoutEffect(): void
    {
        $withoutKey = new TwoFactorAvailability(new TwoFactorSecretCipher(''), false, true);

        self::assertTrue($withoutKey->isRequiredForAdminsConfigured());
        self::assertFalse($withoutKey->isRequiredForAdmins());
    }

    /**
     * @return iterable<string, array{string, bool, bool, list<string>, bool}>
     */
    public static function obligation(): iterable
    {
        // key, demo mode, required for admins, roles => required
        yield 'administrator' => [self::KEY, false, true, [UserRole::USER, UserRole::ADMIN], true];
        yield 'regular user' => [self::KEY, false, true, [UserRole::USER], false];
        yield 'obligation switched off' => [self::KEY, false, false, [UserRole::USER, UserRole::ADMIN], false];
        yield 'never in the demo' => [self::KEY, true, true, [UserRole::USER, UserRole::ADMIN], false];
        yield 'never without a key' => ['', false, true, [UserRole::USER, UserRole::ADMIN], false];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('obligation')]
    public function testObligationAppliesToAdministratorsOnlyWhileTheFeatureIsAvailable(
        string $key,
        bool $demoMode,
        bool $requiredForAdmins,
        array $roles,
        bool $required,
    ): void {
        $availability = new TwoFactorAvailability(new TwoFactorSecretCipher($key), $demoMode, $requiredForAdmins);
        $user = new User()->setUsername('alice')->setRoles($roles);

        $isRequired = $availability->isRequiredFor($user);

        self::assertSame($required, $isRequired);
    }
}
