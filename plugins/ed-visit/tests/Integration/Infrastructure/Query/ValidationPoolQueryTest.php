<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\Infrastructure\Query;

use App\Allocation\Domain\Entity\Hospital;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use Cois\Plugin\EdVisit\Application\Contract\ValidationPoolReaderInterface;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Validation samples per hospital for the data pool table (#1402), on hand-written rows:
 *
 * - Alpha: sample 1 (drawn 2026-11-02) with three cases, two of them judged; sample 2 (drawn 2026-11-09)
 *   without cases.
 * - Beta: one sample (drawn 2026-11-05) with one open case.
 * - Gamma: no sample.
 */
#[ResetDatabase]
final class ValidationPoolQueryTest extends KernelTestCase
{
    use EncounterTestFixtures;
    use Factories;

    private Hospital $alpha;

    private Hospital $beta;

    private Hospital $gamma;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->alpha = $this->hospital($this->user());
        $this->beta = $this->hospital($this->user());
        $this->gamma = $this->hospital($this->user());

        $first = $this->sample($this->alpha, '2026-11-02 10:00:00');
        $this->item($first, 1, 'correct');
        $this->item($first, 2, 'wrong');
        $this->item($first, 3, null);
        $this->sample($this->alpha, '2026-11-09 10:00:00');
        $this->item($this->sample($this->beta, '2026-11-05 10:00:00'), 1, null);
    }

    public function testCountsSamplesCasesAndJudgedCasesPerHospital(): void
    {
        $pool = $this->reader()->poolOf([(int) $this->alpha->getId(), (int) $this->beta->getId(), (int) $this->gamma->getId()]);

        self::assertEquals([
            (int) $this->alpha->getId() => ['samples' => 2, 'items' => 3, 'judged' => 2, 'latest_sample' => new \DateTimeImmutable('2026-11-09 10:00:00')],
            (int) $this->beta->getId() => ['samples' => 1, 'items' => 1, 'judged' => 0, 'latest_sample' => new \DateTimeImmutable('2026-11-05 10:00:00')],
        ], $pool, 'Gamma has no sample and is missing.');
    }

    public function testOnlyTheGivenHospitalsAreRead(): void
    {
        self::assertSame([(int) $this->beta->getId()], array_keys($this->reader()->poolOf([(int) $this->beta->getId()])));
        self::assertSame([], $this->reader()->poolOf([]));
    }

    private function sample(Hospital $hospital, string $createdAt): int
    {
        return (int) $this->connection()->fetchOne(
            "INSERT INTO encounter_validation_sample (period_from, period_to, sample_size, seed, matcher_version, score_bands, population, created_at, hospital_id)
             VALUES ('2026-10-01', '2026-10-31', 20, 1, 'test', '[]', '{}', ?, ?) RETURNING id",
            [$createdAt, $hospital->getId()],
        );
    }

    private function item(int $sampleId, int $position, ?string $verdict): void
    {
        $this->connection()->executeStatement(
            "INSERT INTO encounter_validation_item (position, stratum, verdict, decided_at, sample_id) VALUES (?, 'unlinked_visit', ?, ?, ?)",
            [$position, $verdict, null === $verdict ? null : '2026-11-10 10:00:00', $sampleId],
        );
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    private function reader(): ValidationPoolReaderInterface
    {
        $reader = self::getContainer()->get(ValidationPoolReaderInterface::class);
        self::assertInstanceOf(ValidationPoolReaderInterface::class, $reader);

        return $reader;
    }
}
