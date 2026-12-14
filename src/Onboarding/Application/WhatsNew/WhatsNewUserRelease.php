<?php

declare(strict_types=1);

namespace App\Onboarding\Application\WhatsNew;

/**
 * One release of the "What's new for you" card for one account on the admin detail page (#2476). $clicksRecorded is
 * false for releases shown before clicks were recorded (v0.3).
 *
 * @psalm-suppress PossiblyUnusedProperty Read by the admin onboarding detail template.
 */
final readonly class WhatsNewUserRelease
{
    /**
     * @param list<WhatsNewUserItem> $items
     */
    public function __construct(
        public string $releaseKey,
        public \DateTimeImmutable $installedAt,
        public bool $reached,
        public ?\DateTimeImmutable $dismissedAt,
        public bool $clicksRecorded,
        public array $items,
    ) {
    }
}
