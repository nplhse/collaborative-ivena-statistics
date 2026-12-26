<?php

declare(strict_types=1);

namespace App\Encounter\Contract\Assignment;

/**
 * One lock per hospital that serialises the writes deciding which encounter a clinical record belongs to
 * (ADR 037, #1307). Held until the end of the caller's transaction; call it inside one.
 *
 * The manual decisions on assignment conflicts, the encounter import, the cleanup and the matcher of the ED visit
 * plugin take it.
 */
interface EncounterHospitalLockInterface
{
    /**
     * Blocks until the lock of the hospital is free, then holds it until the transaction ends.
     *
     * @throws \LogicException when called outside a transaction
     */
    public function lock(int $hospitalId): void;
}
