<?php

declare(strict_types=1);

namespace App\User\Application\Reauthentication;

/**
 * Outcome of CurrentCredentialCheck: over the attempt limit, or which of password and code were right. The caller
 * shows the errors in its own form and translation domain.
 */
final readonly class CurrentCredentialCheckResult
{
    private function __construct(
        public bool $tooManyAttempts,
        public bool $passwordValid,
        public bool $codeValid,
    ) {
    }

    public static function tooManyAttempts(): self
    {
        return new self(true, false, false);
    }

    public static function checked(bool $passwordValid, bool $codeValid): self
    {
        return new self(false, $passwordValid, $codeValid);
    }

    public function isConfirmed(): bool
    {
        return !$this->tooManyAttempts && $this->passwordValid && $this->codeValid;
    }
}
