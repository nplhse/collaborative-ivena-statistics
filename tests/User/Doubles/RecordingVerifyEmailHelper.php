<?php

declare(strict_types=1);

namespace App\Tests\User\Doubles;

use Symfony\Component\HttpFoundation\Request;
use SymfonyCasts\Bundle\VerifyEmail\Model\VerifyEmailSignatureComponents;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

/**
 * Records which account and address a link was checked against. `validateEmailConfirmationFromRequest()` is declared
 * only with `@method` on the interface, so PHPUnit cannot mock it.
 */
final class RecordingVerifyEmailHelper implements VerifyEmailHelperInterface
{
    /** @var list<array{string, string}> */
    public array $validated = [];

    /**
     * @param array<string, mixed> $extraParams
     */
    #[\Override]
    public function generateSignature(string $routeName, string $userId, string $userEmail, array $extraParams = []): VerifyEmailSignatureComponents
    {
        throw new \LogicException('Not used.');
    }

    #[\Override]
    public function validateEmailConfirmation(string $signedUrl, string $userId, string $userEmail): void
    {
        throw new \LogicException('Not used.');
    }

    public function validateEmailConfirmationFromRequest(Request $request, string $userId, string $userEmail): void
    {
        $this->validated[] = [$userId, $userEmail];
    }
}
