<?php

declare(strict_types=1);

namespace App\Tests\User\Functional\Command;

use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class UnlockAccountCommandTest extends KernelTestCase
{
    use Factories;

    public function testLiftsTheLockAfterConfirmation(): void
    {
        $user = $this->lockedUser();
        $tester = $this->createCommandTester();
        $tester->setInputs(['yes']);

        $tester->execute(['user' => (string) $user->getId()]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('The sign-in lock of "locked-user" is lifted.', $tester->getDisplay());
        self::assertNull($this->reload($user)->getLoginLockedUntil());
        self::assertSame(
            1,
            (int) self::getContainer()->get(Connection::class)->fetchOne("SELECT COUNT(*) FROM audit_log WHERE intent = 'user.login.account_unlocked'"),
        );
    }

    public function testDoesNothingWithoutConfirmation(): void
    {
        $user = $this->lockedUser();
        $tester = $this->createCommandTester();
        $tester->setInputs(['no']);

        $tester->execute(['user' => (string) $user->getId()]);

        self::assertStringContainsString('Aborted.', $tester->getDisplay());
        self::assertNotNull($this->reload($user)->getLoginLockedUntil());
    }

    public function testAnAccountWithoutLockNeedsNothing(): void
    {
        $user = UserFactory::new(['username' => 'free-user'])->create();
        $tester = $this->createCommandTester();

        $tester->execute(['user' => (string) $user->getId()]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Sign-in of "free-user" is not locked.', $tester->getDisplay());
    }

    public function testUnknownUserFails(): void
    {
        $tester = $this->createCommandTester();

        $tester->execute(['user' => '999999']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('No user found with ID 999999.', $tester->getDisplay());
    }

    public function testAValueThatIsNoIdIsRejected(): void
    {
        $tester = $this->createCommandTester();

        $tester->execute(['user' => 'locked-user']);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
    }

    private function lockedUser(): User
    {
        $user = UserFactory::new(['username' => 'locked-user'])->create();
        $user->lockLoginUntil(new \DateTimeImmutable('+3 hours'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        return $user;
    }

    private function createCommandTester(): CommandTester
    {
        // Keeps the kernel the test already booted, so its entity manager stays in use.
        $application = new Application(self::$kernel ?? self::bootKernel());

        return new CommandTester($application->find('app:user:unlock'));
    }

    private function reload(User $user): User
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $stored = $entityManager->find(User::class, $user->getId());
        self::assertInstanceOf(User::class, $stored);

        return $stored;
    }
}
