<?php

declare(strict_types=1);

namespace App\Tests\User\Unit\Application\Reauthentication;

use App\User\Application\Reauthentication\CurrentCredentialCheck;
use App\User\Application\Reauthentication\CurrentCredentialCheckResult;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * Password and second factor before an irreversible action (#1575, #2515): the stubs accept the password "secret", the
 * TOTP code "123456" and the backup code "ABCDEFGHJK"; the limit allows 2 attempts.
 */
#[CoversClass(CurrentCredentialCheck::class)]
#[CoversClass(CurrentCredentialCheckResult::class)]
final class CurrentCredentialCheckTest extends TestCase
{
    public function testTheRightPasswordConfirmsAnAccountWithoutSecondFactor(): void
    {
        $result = $this->check()->check(new User(), 'secret', null);

        self::assertTrue($result->isConfirmed());
        self::assertFalse($result->tooManyAttempts);
    }

    public function testAWrongOrMissingPasswordIsRefused(): void
    {
        $check = $this->check();

        $wrong = $check->check(new User(), 'wrong', null);
        self::assertFalse($wrong->isConfirmed());
        self::assertFalse($wrong->passwordValid);
        self::assertTrue($wrong->codeValid);

        self::assertFalse($check->check(new User(), null, null)->passwordValid);
    }

    public function testWithSecondFactorTheCodeIsNeeded(): void
    {
        $check = $this->check(limit: 10);
        $user = $this->userWithTwoFactor();

        self::assertFalse($check->check($user, 'secret', null)->codeValid);
        self::assertFalse($check->check($user, 'secret', '654321')->isConfirmed());
        self::assertTrue($check->check($user, 'secret', ' 123456 ')->isConfirmed());
        self::assertTrue($check->check($user, 'secret', 'ABCDEFGHJK')->isConfirmed());

        $wrongPassword = $check->check($user, 'wrong', '123456');
        self::assertFalse($wrongPassword->isConfirmed());
        self::assertTrue($wrongPassword->codeValid);
    }

    public function testEveryCheckTakesAnAttemptAndOverTheLimitNothingIsChecked(): void
    {
        $check = $this->check(limit: 2);
        $user = new User();

        self::assertFalse($check->check($user, 'wrong', null)->tooManyAttempts);
        self::assertFalse($check->check($user, 'secret', null)->tooManyAttempts);

        $third = $check->check($user, 'secret', null);
        self::assertTrue($third->tooManyAttempts);
        self::assertFalse($third->isConfirmed());
    }

    private function check(int $limit = 2): CurrentCredentialCheck
    {
        $hasher = $this->createStub(UserPasswordHasherInterface::class);
        $hasher->method('isPasswordValid')->willReturnCallback(static fn (User $user, string $password): bool => 'secret' === $password);
        $totp = $this->createStub(TotpAuthenticatorInterface::class);
        $totp->method('checkCode')->willReturnCallback(static fn (User $user, string $code): bool => '123456' === $code);

        return new CurrentCredentialCheck($hasher, $totp, new RateLimiterFactory([
            'id' => 'account_deletion_attempt',
            'policy' => 'fixed_window',
            'limit' => $limit,
            'interval' => '15 minutes',
        ], new InMemoryStorage()));
    }

    private function userWithTwoFactor(): User
    {
        $user = new User();
        // Lowest bcrypt cost: the default cost makes every check take about 0.25 s.
        $user->enableTotpAuthentication('encrypted', 'JBSWY3DPEHPK3PXP', [password_hash('ABCDEFGHJK', \PASSWORD_BCRYPT, ['cost' => 4])], new \DateTimeImmutable('2026-11-22 12:00:00'));

        return $user;
    }
}
