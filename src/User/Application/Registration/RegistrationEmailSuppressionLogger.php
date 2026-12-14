<?php

declare(strict_types=1);

namespace App\User\Application\Registration;

use App\Shared\Application\Privacy\KeyedHash;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class RegistrationEmailSuppressionLogger
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by Symfony DI container. */
    public function __construct(
        #[Autowire(service: 'monolog.logger')]
        private LoggerInterface $logger,
        private KeyedHash $keyedHash,
    ) {
    }

    public function log(string $email, ?string $clientIp, ?string $matchedSuffix): void
    {
        $this->logger->info('registration suppressed by blocked email domain', [
            'email_hash' => $this->keyedHash->of('email', mb_strtolower(trim($email))),
            'client_ip_hash' => $this->keyedHash->ofIp($clientIp),
            'matched_suffix' => $matchedSuffix,
        ]);
    }
}
