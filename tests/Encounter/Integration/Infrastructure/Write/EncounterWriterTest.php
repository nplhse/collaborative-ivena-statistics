<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\Write;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Contract\Assignment\EncounterBaseData;
use App\Encounter\Contract\Import\EncounterWriterInterface;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The core writer of encounters for schema plugins (#2885).
 */
#[ResetDatabase]
final class EncounterWriterTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use EncounterDataFixtures;

    private Hospital $hospital;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->hospital = $this->encounterHospital();
        self::mockTime('2026-11-01 12:00:00');
    }

    public function testCreateStoresTheBaseDataAndReturnsTheId(): void
    {
        $id = $this->writer()->create($this->baseData('2026-10-12 08:15:00', 40, 'F'));

        self::assertSame(
            ['key_generation' => 1, 'case_key' => hash('sha256', 'case'), 'anchor_at' => '2026-10-12 08:15:00', 'age' => 40, 'gender' => 'F', 'created_at' => '2026-11-01 12:00:00', 'allocation_id' => null],
            $this->row($id),
        );
    }

    public function testUpdateChangesTheBaseDataAndKeepsTheCreationTime(): void
    {
        $id = $this->writer()->create($this->baseData('2026-10-12 08:15:00', 40, 'F'));
        self::mockTime('2026-11-02 09:00:00');

        $this->writer()->update($id, $this->baseData('2026-10-12 08:20:00', 41, 'X'));

        $row = $this->row($id);
        self::assertSame(['2026-10-12 08:20:00', 41, 'X', '2026-11-01 12:00:00'], [$row['anchor_at'], $row['age'], $row['gender'], $row['created_at']]);
    }

    public function testUpdateOfAnEncounterOfAnotherKeyGenerationIsRefused(): void
    {
        $id = $this->writer()->create($this->baseData('2026-10-12 08:15:00', 40, 'F'));

        $this->expectException(\LogicException::class);

        $this->writer()->update($id, $this->baseData('2026-10-12 08:15:00', 40, 'F', keyGeneration: 2));
    }

    private function baseData(string $anchor, int $age, string $gender, int $keyGeneration = 1): EncounterBaseData
    {
        return new EncounterBaseData((int) $this->hospital->getId(), $keyGeneration, hash('sha256', 'case'), new \DateTimeImmutable($anchor), $age, $gender);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $id): array
    {
        /** @var array<string, mixed> $row */
        $row = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT key_generation, case_key, anchor_at, age, gender, created_at, allocation_id FROM encounter WHERE id = ?',
            [$id],
        );

        return $row;
    }

    private function writer(): EncounterWriterInterface
    {
        return self::getContainer()->get(EncounterWriterInterface::class);
    }
}
