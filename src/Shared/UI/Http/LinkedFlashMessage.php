<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

use Symfony\Component\Translation\TranslatableMessage;

/**
 * A flash message with a link to the next step. Pass it to `addFlash()` like a `TranslatableMessage`.
 */
final readonly class LinkedFlashMessage
{
    public function __construct(
        public TranslatableMessage $message,
        public TranslatableMessage $linkLabel,
        public string $url,
    ) {
    }
}
