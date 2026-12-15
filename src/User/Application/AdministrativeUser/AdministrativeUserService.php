<?php

declare(strict_types=1);

namespace App\User\Application\AdministrativeUser;

use App\User\Domain\Entity\User;

interface AdministrativeUserService
{
    /**
     * @throws AdministrativeUserValidationException
     * @throws IdentityTakenException
     */
    public function create(CreateUserInput $input): User;

    public function isIdentityTaken(string $username, string $email): bool;

    public function findById(int $id): ?User;

    /**
     * Whether an administrator other than $user can still sign in (#2505): enabled, verified and not removed.
     */
    public function hasOtherActiveAdministrator(User $user): bool;

    public function promoteToAdmin(User $user): void;

    /**
     * @throws LastAdministratorException
     */
    public function demoteFromAdmin(User $user): void;

    /**
     * Rows of other tables that refer to the account, per `table.column` (ADR 052, section 7). An account with history
     * is not deleted but removed by pseudonymisation.
     *
     * @return array<string, int>
     */
    public function history(User $user): array;

    /**
     * Deletes an account without history (ADR 052, section 7). Like the account removal, it first erases what other
     * contexts keep about the account, including its personal values in the audit log.
     *
     * @throws UserNotDeletableException
     */
    public function delete(User $user): void;
}
