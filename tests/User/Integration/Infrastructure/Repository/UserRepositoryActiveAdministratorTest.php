<?php

declare(strict_types=1);

namespace App\Tests\User\Integration\Infrastructure\Repository;

use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Infrastructure\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * #2505: the last-administrator guards only count administrators who can still sign in.
 */
final class UserRepositoryActiveAdministratorTest extends DatabaseKernelTestCase
{
    private UserRepository $repository;

    private EntityManagerInterface $entityManager;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->repository = self::getContainer()->get(UserRepository::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testDisabledUnverifiedAndRemovedAdministratorsAndOtherUsersDoNotCount(): void
    {
        $alice = $this->admin('alice');
        $this->admin('disabled', ['isEnabled' => false]);
        $this->admin('unverified', ['isVerified' => false]);
        // Only the removal marker: pseudonymise() would also drop the role and so prove nothing.
        $removed = $this->admin('removed');
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE "user" SET deleted_at = :at WHERE id = :id',
            ['at' => '2026-12-01 10:00:00', 'id' => $removed->getId()],
        );
        $this->entityManager->clear();
        UserFactory::createOne(['username' => 'participant', 'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);

        self::assertFalse($this->repository->hasOtherActiveAdministrator($alice));
    }

    public function testAnotherActiveAdministratorCountsButNotTheAccountItself(): void
    {
        $alice = $this->admin('alice');
        $bob = $this->admin('bob');
        $disabled = $this->admin('disabled', ['isEnabled' => false]);

        self::assertTrue($this->repository->hasOtherActiveAdministrator($alice));
        self::assertTrue($this->repository->hasOtherActiveAdministrator($disabled));

        $bob->setIsEnabled(false);
        $this->entityManager->flush();

        self::assertFalse($this->repository->hasOtherActiveAdministrator($alice));
        self::assertTrue($this->repository->hasOtherActiveAdministrator($disabled));
    }

    /**
     * A participant and a disabled administrator have lower ids than 'alice' and 'bob'. Expected: 'alice'.
     */
    public function testTheFirstActiveAdministratorHasTheLowestId(): void
    {
        UserFactory::new()->asParticipant()->create(['username' => 'admin']);
        $this->admin('disabled', ['isEnabled' => false]);
        $alice = $this->admin('alice');
        $this->admin('bob');

        self::assertSame($alice->getId(), $this->repository->findFirstActiveAdministrator()?->getId());
    }

    public function testWithoutAnActiveAdministratorThereIsNoFirstOne(): void
    {
        $this->admin('disabled', ['isEnabled' => false]);

        self::assertNull($this->repository->findFirstActiveAdministrator());
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function admin(string $username, array $attributes = []): User
    {
        return UserFactory::new()->asAdmin()->create(['username' => $username, 'email' => $username.'@example.test'] + $attributes);
    }
}
