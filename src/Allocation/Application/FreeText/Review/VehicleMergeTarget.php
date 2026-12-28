<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Review;

use App\Allocation\Application\Contracts\VehicleLookupInterface;
use App\Allocation\Application\Contracts\VehicleReviewReaderInterface;
use App\Allocation\Application\FreeText\Extraction\CallSignExtractor;
use App\Allocation\Domain\Entity\Vehicle;
use App\Shared\Domain\DatabaseId;

/**
 * The spelling an administrator merges into (ADR 054): a suggested spelling by its id, or a spelling typed as written,
 * for example `MTK 3-83-1`, which must name exactly one spelling.
 */
final readonly class VehicleMergeTarget
{
    public function __construct(
        private VehicleReviewReaderInterface $query,
        private VehicleLookupInterface $vehicles,
        private CallSignExtractor $extractor,
    ) {
    }

    public function resolve(string $targetId, string $spelling): ?Vehicle
    {
        if (ctype_digit($targetId)) {
            $id = DatabaseId::fromInput($targetId);

            return null !== $id ? $this->vehicles->findById($id) : null;
        }

        $occurrence = $this->extractor->extract($spelling)[0] ?? null;
        if (null === $occurrence) {
            return null;
        }

        $ids = $this->query->findSpellings($occurrence->regionCode, $occurrence->callSign);

        return 1 === \count($ids) ? $this->vehicles->findById($ids[0]) : null;
    }
}
