<?php

declare(strict_types=1);

namespace App\Tests\User\Unit\Domain\Entity;

use App\User\Domain\Entity\User;
use PHPUnit\Framework\TestCase;

/**
 * A new address waits as pending until it is confirmed (#2712); the current address keeps working until then.
 */
final class UserEmailChangeTest extends TestCase
{
    public function testARequestedAddressIsPendingAndLeavesTheCurrentOneAlone(): void
    {
        $user = $this->verifiedUser();

        $user->requestEmailChange('  Alice.New@Example.TEST ');

        self::assertSame('alice.new@example.test', $user->getPendingEmail());
        self::assertSame('alice@example.test', $user->getEmail());
        self::assertTrue($user->isVerified());
    }

    public function testAnotherRequestReplacesThePendingAddress(): void
    {
        $user = $this->verifiedUser();
        $user->requestEmailChange('first@example.test');

        $user->requestEmailChange('second@example.test');

        self::assertSame('second@example.test', $user->getPendingEmail());
    }

    public function testTheCurrentAddressCancelsThePendingChange(): void
    {
        $user = $this->verifiedUser();
        $user->requestEmailChange('alice.new@example.test');

        $user->requestEmailChange('ALICE@example.test');

        self::assertNull($user->getPendingEmail());
    }

    public function testCancelClearsThePendingAddress(): void
    {
        $user = $this->verifiedUser();
        $user->requestEmailChange('alice.new@example.test');

        $user->cancelEmailChange();

        self::assertNull($user->getPendingEmail());
        self::assertSame('alice@example.test', $user->getEmail());
    }

    public function testConfirmingMovesThePendingAddressAndMarksItVerified(): void
    {
        $user = new User()->setEmail('alice@example.test');
        $user->requestEmailChange('alice.new@example.test');

        $user->confirmEmailChange();

        self::assertSame('alice.new@example.test', $user->getEmail());
        self::assertNull($user->getPendingEmail());
        self::assertTrue($user->isVerified());
    }

    public function testConfirmingWithoutAPendingAddressIsAnError(): void
    {
        $this->expectException(\LogicException::class);

        $this->verifiedUser()->confirmEmailChange();
    }

    public function testRemovingTheAccountClearsThePendingAddress(): void
    {
        $user = $this->verifiedUser();
        new \ReflectionProperty(User::class, 'id')->setValue($user, 42);
        $user->requestEmailChange('alice.new@example.test');

        $user->pseudonymise('!removed', new \DateTimeImmutable('2026-12-17 12:00:00'));

        self::assertNull($user->getPendingEmail());
    }

    private function verifiedUser(): User
    {
        return new User()->setEmail('alice@example.test')->setIsVerified(true);
    }
}
