<?php

declare(strict_types=1);

namespace App\Statistics\Application\CellSuppression;

use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\User\Domain\Entity\User;

/**
 * The viewer side of {@see CellSuppression} (#1858): administrators are exempt, everybody else is restricted, with the
 * hospitals they hold the Statistics permission for as their own.
 */
final readonly class CellSuppressionViewer
{
    public function __construct(
        private HospitalAccessInterface $hospitalAccess,
    ) {
    }

    /**
     * @return list<int>|null the viewer's own hospitals, or null when no cell is hidden from this viewer
     */
    public function ownHospitalIds(?User $viewer): ?array
    {
        if (!$viewer instanceof User) {
            return [];
        }

        if ($this->hospitalAccess->isAdminHospitalScopeUser($viewer)) {
            return null;
        }

        return $this->hospitalAccess->accessibleHospitalIds($viewer);
    }

    /**
     * An empty context for the viewer; queries add the hospitals behind the cells.
     */
    public function context(?User $viewer): CellSuppressionContext
    {
        return new CellSuppressionContext($this->ownHospitalIds($viewer));
    }
}
