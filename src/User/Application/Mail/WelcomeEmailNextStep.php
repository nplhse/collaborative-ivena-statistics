<?php

declare(strict_types=1);

namespace App\User\Application\Mail;

final readonly class WelcomeEmailNextStep
{
    public function __construct(
        public string $titleKey,
        public string $descriptionKey,
        public string $route,
    ) {
    }
}
