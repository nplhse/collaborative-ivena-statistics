<?php

declare(strict_types=1);

namespace App\Encounter\Contract\Display;

/**
 * One further field of a pending record on the conflict detail page (#1402): a label (translation key of `domain`)
 * and the value as the schema formats it.
 *
 * @psalm-suppress PossiblyUnusedProperty Read by the conflict detail page.
 */
final readonly class PendingRecordField
{
    /**
     * @psalm-suppress PossiblyUnusedMethod Contract for encounter schema plugins (ADR 037); plugins and tests call it.
     */
    public function __construct(
        public string $label,
        public string $domain,
        public ?string $value,
    ) {
    }
}
