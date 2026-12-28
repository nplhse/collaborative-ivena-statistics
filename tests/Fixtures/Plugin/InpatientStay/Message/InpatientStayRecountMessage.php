<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay\Message;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * A message of the test bundle routed by `#[AsMessage]` to a transport of the application (#2891).
 */
#[AsMessage('async_priority_low')]
final readonly class InpatientStayRecountMessage
{
    public function __construct(
        public int $hospitalId,
    ) {
    }
}
