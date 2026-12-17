<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Repository;

use App\Allocation\Application\Contracts\VehicleRegistryInterface;
use App\Allocation\Application\FreeText\Extraction\VehicleKey;
use App\Allocation\Domain\Enum\VehicleDispatchAreaBasis;
use App\Allocation\Domain\Enum\VehicleStatus;
use App\Allocation\Domain\Enum\VehicleTypeBasis;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Get-or-create of vehicle spellings with `INSERT … ON CONFLICT DO NOTHING` (ADR 054). The two partial unique indexes
 * of `vehicle` decide the conflict, so parallel imports never create a second row. Ids are remembered per run.
 *
 * @psalm-suppress UnusedClass Wired via VehicleRegistryInterface autowiring.
 */
final class VehicleRegistry implements VehicleRegistryInterface
{
    /** @var array<string, int> */
    private array $ids = [];

    private int $created = 0;

    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
    ) {
    }

    #[\Override]
    public function reset(): void
    {
        $this->ids = [];
        $this->created = 0;
    }

    #[\Override]
    public function idFor(VehicleKey $key): int
    {
        $cacheKey = $key->cacheKey();
        if (isset($this->ids[$cacheKey])) {
            return $this->ids[$cacheKey];
        }

        $inserted = $this->connection->fetchOne(
            <<<'SQL'
INSERT INTO vehicle (region_code, call_sign, dispatch_area_id, dispatch_area_basis, type, type_basis, status, created_at)
VALUES (:region_code, :call_sign, :dispatch_area_id, :dispatch_area_basis, :type, :type_basis, :status, :created_at)
ON CONFLICT DO NOTHING
RETURNING id
SQL,
            [
                'region_code' => $key->regionCode,
                'call_sign' => $key->callSign,
                'dispatch_area_id' => $key->assumedDispatchAreaId,
                'dispatch_area_basis' => null === $key->assumedDispatchAreaId ? null : VehicleDispatchAreaBasis::ASSUMED->value,
                'type' => $key->proposedType->value,
                'type_basis' => VehicleTypeBasis::MIDDLE_GROUP->value,
                'status' => VehicleStatus::PROPOSED->value,
                'created_at' => $this->clock->now()->format('Y-m-d H:i:s'),
            ],
        );

        if (false !== $inserted) {
            ++$this->created;

            return $this->ids[$cacheKey] = (int) $inserted;
        }

        $existing = null === $key->regionCode
            ? $this->connection->fetchOne(
                'SELECT id FROM vehicle WHERE region_code IS NULL AND dispatch_area_id = :area AND call_sign = :call_sign',
                ['area' => $key->assumedDispatchAreaId, 'call_sign' => $key->callSign],
            )
            : $this->connection->fetchOne(
                'SELECT id FROM vehicle WHERE region_code = :code AND call_sign = :call_sign',
                ['code' => $key->regionCode, 'call_sign' => $key->callSign],
            );

        if (false === $existing) {
            throw new \RuntimeException('A vehicle row was neither created nor found.');
        }

        return $this->ids[$cacheKey] = (int) $existing;
    }

    #[\Override]
    public function createdCount(): int
    {
        return $this->created;
    }
}
