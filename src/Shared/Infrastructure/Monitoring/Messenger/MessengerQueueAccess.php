<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Monitoring\Messenger;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Tells whether the queues are in the table messenger_messages of the application database (ADR 003, ADR 061). With
 * another transport, connection or table the application cannot see waiting work: an empty result then means
 * "unknown", not "nothing to do" (#3501). The failure queue always uses this table (config/packages/messenger.yaml).
 */
final readonly class MessengerQueueAccess
{
    private const string TABLE = 'messenger_messages';

    public function __construct(
        #[Autowire(env: 'MESSENGER_TRANSPORT_DSN')]
        #[\SensitiveParameter]
        private string $dsn,
    ) {
    }

    public function isReadable(): bool
    {
        if (1 !== preg_match('#^doctrine://default/?(?:\?(?<query>.*))?$#', $this->dsn, $matches)) {
            return false;
        }

        parse_str($matches['query'] ?? '', $options);

        return self::TABLE === ($options['table_name'] ?? self::TABLE);
    }
}
