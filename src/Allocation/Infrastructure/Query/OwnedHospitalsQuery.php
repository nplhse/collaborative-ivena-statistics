<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Query;

use App\Allocation\Application\Contracts\OwnedHospitalsReaderInterface;
use Doctrine\DBAL\Connection;

final readonly class OwnedHospitalsQuery implements OwnedHospitalsReaderInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function ownedHospitalIds(int $userId): array
    {
        return array_map(
            intval(...),
            $this->connection->fetchFirstColumn('SELECT id FROM hospital WHERE owner_id = :userId ORDER BY id', ['userId' => $userId]),
        );
    }
}
