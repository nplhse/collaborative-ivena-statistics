<?php

declare(strict_types=1);

namespace App\Onboarding\Application\WhatsNew;

use App\Onboarding\Domain\Enum\WhatsNewItemKey;

/**
 * One item of a release for one account on the admin detail page (#2476): whether it applies, when it was opened
 * and whether the account shows it done (null: the account cannot tell).
 *
 * @psalm-suppress PossiblyUnusedProperty Read by the admin onboarding detail template.
 */
final readonly class WhatsNewUserItem
{
    public function __construct(
        public WhatsNewItemKey $key,
        public bool $applies,
        public ?\DateTimeImmutable $openedAt,
        public ?bool $done,
    ) {
    }
}
