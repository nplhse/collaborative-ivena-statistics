<?php

declare(strict_types=1);

namespace App\Analytics\Application\RequestTracking;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class AnalyticsUserKeyGenerator
{
    public function __construct(
        #[Autowire(param: 'app.hash_key')]
        private string $hashKey,
    ) {
    }

    public function generate(int $userId): string
    {
        return hash_hmac('sha256', (string) $userId, $this->hashKey);
    }
}
