<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Domain\Entity;

use App\Encounter\Domain\Entity\EncounterKeyState;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Doctrine mapping of EncounterKeyState: column round-trip and one state per hospital. The isRetired() logic is
 * tested in tests/Encounter/Unit/Domain/Entity/EncounterKeyStateTest.
 */
#[ResetDatabase]
final class EncounterKeyStateTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use EncounterDataFixtures;
    use Factories;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testANewStateIsStoredAtTheFirstGenerationWithoutCheckValue(): void
    {
        self::mockTime('2026-11-12 09:30:00');
        $hospital = $this->encounterHospital();
        $em = $this->encounterEntityManager();
        $stored = new EncounterKeyState($hospital);
        $em->persist($stored);
        $em->flush();
        $em->clear();

        $state = $em->getRepository(EncounterKeyState::class)->findOneBy(['hospital' => $hospital->getId()]);

        self::assertInstanceOf(EncounterKeyState::class, $state);
        self::assertSame($stored->getId(), $state->getId());
        self::assertSame($hospital->getId(), $state->getHospital()->getId());
        self::assertSame(EncounterKeyState::FIRST_GENERATION, $state->getKeyGeneration());
        self::assertNull($state->getActiveCheckValue());
        self::assertSame([], $state->getRetiredCheckValues());
        self::assertFalse($state->isKeyChangeInProgress());
        self::assertEquals(new \DateTimeImmutable('2026-11-12 09:30:00'), $state->getCreatedAt());
    }

    public function testTheColumnsWrittenByTheKeyChangeAreReadBack(): void
    {
        $hospital = $this->encounterHospital();
        $em = $this->encounterEntityManager();
        $em->persist(new EncounterKeyState($hospital));
        $em->flush();
        // Written by the key change (#1050); set directly here.
        $em->getConnection()->executeStatement(
            'UPDATE encounter_key_state SET key_generation = 2, active_check_value = ?, retired_check_values = ?, key_change_in_progress = true WHERE hospital_id = ?',
            [str_repeat('b', 64), json_encode([str_repeat('a', 64)]), $hospital->getId()],
        );
        $em->clear();

        $state = $em->getRepository(EncounterKeyState::class)->findOneBy(['hospital' => $hospital->getId()]);

        self::assertInstanceOf(EncounterKeyState::class, $state);
        self::assertSame(2, $state->getKeyGeneration());
        self::assertSame(str_repeat('b', 64), $state->getActiveCheckValue());
        self::assertSame([str_repeat('a', 64)], $state->getRetiredCheckValues());
        self::assertTrue($state->isRetired(str_repeat('a', 64)), 'The JSON list is read as the list of retired values.');
        self::assertTrue($state->isKeyChangeInProgress());
    }

    public function testOneStatePerHospital(): void
    {
        $hospital = $this->encounterHospital();
        $em = $this->encounterEntityManager();
        $em->persist(new EncounterKeyState($hospital));
        $em->persist(new EncounterKeyState($hospital));

        $this->expectException(UniqueConstraintViolationException::class);

        $em->flush();
    }
}
