<?php

declare(strict_types=1);

namespace App\Tests\User\Unit\Application\Reauthentication;

use App\User\Application\Reauthentication\CurrentCredentialCheck;
use App\User\Application\Reauthentication\CurrentCredentialCheckResult;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Scheb\TwoFactorBundle\Model\PersisterInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Backup\BackupCodeManager;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * Password and second factor before an irreversible action (#1575, #2515): the stubs accept the password "secret", the
 * TOTP code "123456" and the backup codes "ABCDEFGHJK" and "KJHGFEDCBA"; the limit allows 2 attempts.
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
        self::assertTrue($check->check($user, 'secret', 'KJHGFEDCBA')->isConfirmed());

        $wrongPassword = $check->check($user, 'wrong', '123456');
        self::assertFalse($wrongPassword->isConfirmed());
        self::assertTrue($wrongPassword->codeValid);
    }

    public function testABackupCodeThatConfirmsIsUsedUpAndStored(): void
    {
        $persister = $this->createMock(PersisterInterface::class);
        $user = $this->userWithTwoFactor();
        $persister->expects($this->once())->method('persist')->with($user);
        $check = $this->check(limit: 10, persister: $persister);

        self::assertTrue($check->check($user, 'secret', 'abcde-fghjk')->isConfirmed());

        self::assertSame(1, $user->countBackupCodes());
        self::assertFalse($user->isBackupCode('ABCDEFGHJK'));
        $again = $check->check($user, 'secret', 'ABCDEFGHJK');
        self::assertFalse($again->isConfirmed());
        self::assertFalse($again->codeValid);
    }

    public function testABackupCodeStaysWhenThePasswordIsWrong(): void
    {
        $persister = $this->createMock(PersisterInterface::class);
        $persister->expects($this->never())->method('persist');
        $check = $this->check(limit: 10, persister: $persister);
        $user = $this->userWithTwoFactor();

        $result = $check->check($user, 'wrong', 'ABCDEFGHJK');

        self::assertFalse($result->isConfirmed());
        self::assertTrue($result->codeValid);
        self::assertSame(2, $user->countBackupCodes());
        self::assertTrue($user->isBackupCode('ABCDEFGHJK'));
    }

    public function testATotpCodeLeavesTheBackupCodesAlone(): void
    {
        $persister = $this->createMock(PersisterInterface::class);
        $persister->expects($this->never())->method('persist');
        $user = $this->userWithTwoFactor();

        self::assertTrue($this->check(persister: $persister)->check($user, 'secret', '123456')->isConfirmed());
        self::assertSame(2, $user->countBackupCodes());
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

    private function check(int $limit = 2, ?PersisterInterface $persister = null): CurrentCredentialCheck
    {
        $hasher = $this->createStub(UserPasswordHasherInterface::class);
        $hasher->method('isPasswordValid')->willReturnCallback(static fn (User $user, string $password): bool => 'secret' === $password);
        $totp = $this->createStub(TotpAuthenticatorInterface::class);
        $totp->method('checkCode')->willReturnCallback(static fn (User $user, string $code): bool => '123456' === $code);

        return new CurrentCredentialCheck($hasher, $totp, new BackupCodeManager($persister ?? $this->createStub(PersisterInterface::class)), new RateLimiterFactory([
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
        $user->enableTotpAuthentication('encrypted', 'JBSWY3DPEHPK3PXP', [
            password_hash('ABCDEFGHJK', \PASSWORD_BCRYPT, ['cost' => 4]),
            password_hash('KJHGFEDCBA', \PASSWORD_BCRYPT, ['cost' => 4]),
        ], new \DateTimeImmutable('2026-11-22 12:00:00'));

        return $user;
    }
}
