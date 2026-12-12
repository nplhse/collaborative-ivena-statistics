<?php

declare(strict_types=1);

namespace App\Onboarding\Application\WhatsNew;

use App\Onboarding\Domain\Enum\WhatsNewItemKey;

/**
 * One item of a release in the onboarding overview (#2476): reached users it applies to, users who opened it (null:
 * not recorded for the release) and users whose account shows it done (null: the account cannot tell).
 *
 * @psalm-suppress PossiblyUnusedProperty Read by the admin onboarding overview template.
 */
final readonly class WhatsNewItemOverview
{
    public function __construct(
        public WhatsNewItemKey $key,
        public int $applies,
        public ?int $opened,
        public ?int $done,
    ) {
    }
}
