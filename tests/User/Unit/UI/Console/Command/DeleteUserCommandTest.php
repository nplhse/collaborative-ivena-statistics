<?php

declare(strict_types=1);

namespace App\Tests\User\Unit\UI\Console\Command;

use App\Allocation\Domain\Entity\Hospital;
use App\User\Application\AdministrativeUser\AdministrativeUserService;
use App\User\Application\AdministrativeUser\UserNotDeletableException;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use App\User\UI\Console\Command\DeleteUserCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Every answer and refusal of `app:user:delete`, with a stubbed service and the real username constraints. The deletion
 * in the database is in the functional `DeleteUserCommandTest`; that the service itself refuses the last administrator,
 * a hospital owner and a user other records still reference is in `DoctrineAdministrativeUserServiceTest` (integration).
 */
#[CoversClass(DeleteUserCommand::class)]
final class DeleteUserCommandTest extends TestCase
{
    /** @var list<User> */
    private array $deleted = [];

    public function testFailsWhenNotInteractive(): void
    {
        $tester = $this->tester($this->alice());

        $status = $tester->execute(['user' => '7'], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('must be run interactively', $this->display($tester));
        self::assertSame([], $this->deleted);
    }

    public function testDeletesAfterConfirmation(): void
    {
        $alice = $this->alice();
        $tester = $this->tester($alice);
        $tester->setInputs(['yes']);

        $tester->execute(['user' => '7']);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Delete user "alice" (alice@example.test)? This cannot be undone.', $this->display($tester));
        self::assertStringContainsString('Deleted user "alice".', $this->display($tester));
        self::assertSame([$alice], $this->deleted);
    }

    public function testRejectsAValueThatIsNoId(): void
    {
        $tester = $this->tester($this->alice());

        $status = $tester->execute(['user' => 'alice']);

        self::assertSame(Command::INVALID, $status);
        self::assertStringContainsString('Expected the ID of a user, not "alice".', $this->display($tester));
        self::assertSame([], $this->deleted);
    }

    public function testFailsForAnUnknownId(): void
    {
        $tester = $this->tester(null);

        $status = $tester->execute(['user' => '8']);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('No user found with ID 8.', $this->display($tester));
    }

    public function testRefusesTheLastAdministratorBeforeAskingForConfirmation(): void
    {
        $tester = $this->tester($this->alice()->setRoles([UserRole::USER, UserRole::ADMIN]), otherActiveAdministrator: false);

        $status = $tester->execute(['user' => '7']);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString(UserNotDeletableException::LAST_ADMINISTRATOR, $this->display($tester));
        self::assertStringNotContainsString('This cannot be undone', $this->display($tester));
        self::assertSame([], $this->deleted);
    }

    public function testRefusesAHospitalOwnerBeforeAskingForConfirmation(): void
    {
        $tester = $this->tester($this->alice()->addHospital(new Hospital()));

        $status = $tester->execute(['user' => '7']);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString(UserNotDeletableException::OWNS_HOSPITALS, $this->display($tester));
        self::assertStringNotContainsString('This cannot be undone', $this->display($tester));
        self::assertSame([], $this->deleted);
    }

    public function testAnotherAdministratorMayBeDeleted(): void
    {
        $alice = $this->alice()->setRoles([UserRole::USER, UserRole::ADMIN]);
        $tester = $this->tester($alice, otherActiveAdministrator: true);
        $tester->setInputs(['yes']);

        $tester->execute(['user' => '7']);

        $tester->assertCommandIsSuccessful();
        self::assertSame([$alice], $this->deleted);
    }

    public function testAbortDeletesNothing(): void
    {
        $tester = $this->tester($this->alice());
        $tester->setInputs(['no']);

        $tester->execute(['user' => '7']);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Aborted.', $this->display($tester));
        self::assertSame([], $this->deleted);
    }

    public function testRefusesAnAccountWithHistoryBeforeAskingForConfirmation(): void
    {
        $tester = $this->tester($this->alice(), history: ['import.created_by_id' => 2]);

        $tester->setInputs(['yes']);
        $status = $tester->execute(['user' => '7']);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('import.created_by_id: 2', $this->display($tester));
        self::assertStringContainsString('Remove account', $this->display($tester));
        self::assertSame([], $this->deleted);
    }

    public function testReportsWhenOtherRecordsStillReferenceTheUser(): void
    {
        $tester = $this->tester($this->alice(), deleteFails: UserNotDeletableException::referenced());
        $tester->setInputs(['yes']);

        $status = $tester->execute(['user' => '7']);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString(UserNotDeletableException::REFERENCED, $this->display($tester));
        self::assertStringNotContainsString('Deleted user', $this->display($tester));
    }

    private function alice(): User
    {
        return new User()->setUsername('alice')->setEmail('alice@example.test')->setRoles([UserRole::USER]);
    }

    /** The output with SymfonyStyle's line wrapping undone. */
    private function display(CommandTester $tester): string
    {
        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    /**
     * @param array<string, int> $history
     */
    private function tester(?User $found, bool $otherActiveAdministrator = false, ?UserNotDeletableException $deleteFails = null, array $history = []): CommandTester
    {
        $service = $this->createStub(AdministrativeUserService::class);
        $service->method('history')->willReturn($history);
        $service->method('findById')->willReturnCallback(static fn (int $id): ?User => 7 === $id ? $found : null);
        $service->method('hasOtherActiveAdministrator')->willReturn($otherActiveAdministrator);
        $service->method('delete')->willReturnCallback(function (User $user) use ($deleteFails): void {
            if ($deleteFails instanceof UserNotDeletableException) {
                throw $deleteFails;
            }
            $this->deleted[] = $user;
        });

        return new CommandTester(new DeleteUserCommand($service));
    }
}
