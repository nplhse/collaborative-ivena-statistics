<?php

declare(strict_types=1);

namespace App\Tests\Notification\Doubles;

use App\Notification\Application\Contract\NotificationHospitalAccessInterface;
use App\User\Domain\Entity\User;

/**
 * Grants access to a fixed list of hospitals and records the ids of every lookup.
 */
final class RecordingHospitalAccess implements NotificationHospitalAccessInterface
{
    /** @var list<list<int>> */
    public array $calls = [];

    /**
     * @param list<int> $accessible
     */
    public function __construct(private readonly array $accessible)
    {
    }

    #[\Override]
    public function filterAccessible(User $viewer, array $hospitalIds): array
    {
        $this->calls[] = $hospitalIds;

        return array_values(array_intersect($hospitalIds, $this->accessible));
    }
}
