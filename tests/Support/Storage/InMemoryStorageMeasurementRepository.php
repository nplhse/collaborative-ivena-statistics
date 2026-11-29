<?php

declare(strict_types=1);

namespace App\Tests\Support\Storage;

use App\Storage\Application\Contract\StorageMeasurementRepositoryInterface;
use App\Storage\Domain\Entity\StorageMeasurement;

/**
 * Behaves like DoctrineStorageMeasurementRepository (see StorageMeasurementRepositoryContract): a measurement
 * without id gets the next one, and a second save on the same day replaces the values of the stored measurement.
 */
final class InMemoryStorageMeasurementRepository implements StorageMeasurementRepositoryInterface
{
    /** @var array<string, StorageMeasurement> */
    private array $byDay = [];

    private int $lastId = 0;

    public function __construct(StorageMeasurement ...$measurements)
    {
        foreach ($measurements as $measurement) {
            $this->save($measurement);
        }
    }

    #[\Override]
    public function save(StorageMeasurement $measurement): StorageMeasurement
    {
        $day = $measurement->getMeasuredOn()->format('Y-m-d');
        $existing = $this->byDay[$day] ?? null;

        if ($existing instanceof StorageMeasurement) {
            if ($existing !== $measurement) {
                $existing->replaceWith($measurement);
            }

            return $existing;
        }

        $this->byDay[$day] = $this->withId($measurement);
        ksort($this->byDay);

        return $measurement;
    }

    #[\Override]
    public function latest(): ?StorageMeasurement
    {
        return [] === $this->byDay ? null : end($this->byDay);
    }

    #[\Override]
    public function findForDay(\DateTimeImmutable $day): ?StorageMeasurement
    {
        return $this->byDay[$day->format('Y-m-d')] ?? null;
    }

    #[\Override]
    public function findSince(\DateTimeImmutable $day): array
    {
        return array_values(array_filter(
            $this->byDay,
            static fn (string $measuredOn): bool => $measuredOn >= $day->format('Y-m-d'),
            \ARRAY_FILTER_USE_KEY,
        ));
    }

    /**
     * Keeps an id the test set and gives the next one otherwise, as the database sequence would.
     */
    private function withId(StorageMeasurement $measurement): StorageMeasurement
    {
        $id = $measurement->getId();

        if (null === $id) {
            $id = $this->lastId + 1;
            new \ReflectionProperty(StorageMeasurement::class, 'id')->setValue($measurement, $id);
        }

        $this->lastId = max($this->lastId, $id);

        return $measurement;
    }
}
