<?php

declare(strict_types=1);

namespace App\Tests\User\Unit\Infrastructure\Security;

use App\Notification\Application\Contract\NotificationPublisherInterface;
use App\Tests\User\Doubles\InMemoryAccountLockWriter;
use App\Tests\User\Doubles\InMemoryLoginFailureRecorder;
use App\User\Domain\Entity\User;
use App\User\Infrastructure\Security\AccountLock\AccountLock;
use App\User\Infrastructure\Security\LoginFormAuthenticator;
use App\User\Infrastructure\Security\RejectedSignInTimingListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\PasswordHasher\Exception\InvalidPasswordException;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * Which refused sign-ins hash the presented password once (#2807). An active account is hashed later by
 * CheckCredentialsListener, so the listener must not hash it.
 */
#[CoversClass(RejectedSignInTimingListener::class)]
final class RejectedSignInTimingListenerTest extends TestCase
{
    private AccountLock $accountLock;

    private int $hashes = 0;

    private RejectedSignInTimingListener $listener;

    protected function setUp(): void
    {
        $this->accountLock = new AccountLock(
            new RateLimiterFactory(['id' => 'login_account_failure', 'policy' => 'sliding_window', 'limit' => 20, 'interval' => '1 hour'], new InMemoryStorage()),
            new InMemoryAccountLockWriter(),
            $this->createStub(NotificationPublisherInterface::class),
            new MockClock('2026-12-19 10:00:00', 'UTC'),
            new NullLogger(),
            new InMemoryLoginFailureRecorder(),
            true,
        );

        $hasher = $this->createStub(PasswordHasherInterface::class);
        $hasher->method('hash')->willReturnCallback(function (): string {
            ++$this->hashes;

            return 'hash';
        });
        $factory = $this->createStub(PasswordHasherFactoryInterface::class);
        $factory->method('getPasswordHasher')->willReturn($hasher);

        $this->listener = new RejectedSignInTimingListener($factory, $this->accountLock);
    }

    /** @return iterable<string, array{bool, bool, int, int}> */
    public static function accounts(): iterable
    {
        // enabled, verified, failed passwords before, expected hashes
        yield 'active account' => [true, true, 0, 0];
        yield 'disabled account' => [false, true, 0, 1];
        yield 'unverified account' => [true, false, 0, 1];
        yield 'locked account' => [true, true, 20, 1];
    }

    #[DataProvider('accounts')]
    public function testOnlyARefusedAccountIsHashedOnce(bool $enabled, bool $verified, int $failures, int $hashes): void
    {
        $user = $this->user()->setIsEnabled($enabled)->setIsVerified($verified);
        for ($i = 0; $i < $failures; ++$i) {
            $this->accountLock->recordFailedPassword($user);
        }

        $this->listener->onCheckPassport($this->event($user, 'some-password'));

        self::assertSame($hashes, $this->hashes);
    }

    public function testAnEmptyPasswordIsNotHashed(): void
    {
        $this->listener->onCheckPassport($this->event($this->user()->setIsEnabled(false), ''));

        self::assertSame(0, $this->hashes);
    }

    #[DoesNotPerformAssertions]
    public function testAPasswordTheHasherRefusesStillLeadsToTheUsualRefusal(): void
    {
        $hasher = $this->createStub(PasswordHasherInterface::class);
        $hasher->method('hash')->willThrowException(new InvalidPasswordException());
        $factory = $this->createStub(PasswordHasherFactoryInterface::class);
        $factory->method('getPasswordHasher')->willReturn($hasher);
        $listener = new RejectedSignInTimingListener($factory, $this->accountLock);

        $listener->onCheckPassport($this->event($this->user()->setIsEnabled(false), str_repeat('x', 5000)));
    }

    public function testOtherAuthenticatorsAreLeftAlone(): void
    {
        $user = $this->user()->setIsEnabled(false);
        $passport = new Passport(new UserBadge('target', static fn (): User => $user), new PasswordCredentials('some-password'));

        $this->listener->onCheckPassport(new CheckPassportEvent($this->createStub(AuthenticatorInterface::class), $passport));

        self::assertSame(0, $this->hashes);
    }

    private function event(User $user, string $password): CheckPassportEvent
    {
        $passport = new Passport(new UserBadge('target', static fn (): User => $user), new PasswordCredentials($password));

        return new CheckPassportEvent(new \ReflectionClass(LoginFormAuthenticator::class)->newInstanceWithoutConstructor(), $passport);
    }

    private function user(): User
    {
        $user = new User()->setUsername('target')->setIsEnabled(true)->setIsVerified(true);
        new \ReflectionProperty(User::class, 'id')->setValue($user, 7);

        return $user;
    }
}
