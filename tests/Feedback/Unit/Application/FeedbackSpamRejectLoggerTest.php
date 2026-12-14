<?php

declare(strict_types=1);

namespace App\Tests\Feedback\Unit\Application;

use App\Feedback\Application\FeedbackSpamCheckResult;
use App\Feedback\Application\FeedbackSpamRejectLogger;
use App\Feedback\Application\FeedbackSpamVerdict;
use App\Shared\Application\Privacy\KeyedHash;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(FeedbackSpamRejectLogger::class)]
final class FeedbackSpamRejectLoggerTest extends TestCase
{
    private const string SECRET = 'test-secret';

    /** @var list<array{string, array<mixed>}> */
    private array $logged = [];

    public function testLogsTheSpamDecisionWithAHashedGuestAndIp(): void
    {
        $logger = $this->rejectLogger();

        $logger->logRejected(
            user: null,
            guestEmail: ' Honeypot@Example.test ',
            clientIp: '127.0.0.1',
            spamDecision: new FeedbackSpamCheckResult(FeedbackSpamVerdict::REJECT, 100, ['honeypot_filled']),
            rateLimiterHit: '',
        );

        self::assertSame([[
            'feedback submission rejected as spam',
            [
                'spam_score' => 100,
                'spam_reasons' => ['honeypot_filled'],
                'submitter' => 'guest:'.hash_hmac('sha256', 'email:honeypot@example.test', self::SECRET),
                'client_ip_hash' => hash_hmac('sha256', 'ip:127.0.0.1', self::SECRET),
                'is_authenticated' => false,
                'rate_limiter_hit' => null,
            ],
        ]], $this->logged);
    }

    public function testLogsTheRateLimiterOfASignedInUser(): void
    {
        $logger = $this->rejectLogger();

        $logger->logRejected(
            user: $this->userWithId(42),
            guestEmail: null,
            clientIp: '10.0.0.1',
            spamDecision: null,
            rateLimiterHit: 'anonymous_ip',
        );

        self::assertSame([[
            'feedback submission rejected as spam',
            [
                'spam_score' => null,
                'spam_reasons' => [],
                'submitter' => 'user:42',
                'client_ip_hash' => hash_hmac('sha256', 'ip:10.0.0.1', self::SECRET),
                'is_authenticated' => true,
                'rate_limiter_hit' => 'anonymous_ip',
            ],
        ]], $this->logged);
    }

    /** @return iterable<string, array{?User, ?string, ?string, string, string}> */
    public static function unknownSubmitters(): iterable
    {
        yield 'guest with a blank email and no IP' => [null, '   ', null, 'guest:unknown', hash_hmac('sha256', 'ip:unknown', self::SECRET)];
        yield 'guest without email' => [null, null, '127.0.0.2', 'guest:unknown', hash_hmac('sha256', 'ip:127.0.0.2', self::SECRET)];
        yield 'user without id' => [new User(), null, '127.0.0.2', 'user:unknown', hash_hmac('sha256', 'ip:127.0.0.2', self::SECRET)];
    }

    #[DataProvider('unknownSubmitters')]
    public function testLogsUnknownSubmitters(?User $user, ?string $guestEmail, ?string $clientIp, string $submitter, string $ipHash): void
    {
        $logger = $this->rejectLogger();

        $logger->logRejected($user, $guestEmail, $clientIp, null, '');

        self::assertSame([$submitter, $ipHash], [$this->logged[0][1]['submitter'], $this->logged[0][1]['client_ip_hash']]);
    }

    private function rejectLogger(): FeedbackSpamRejectLogger
    {
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(function (string|\Stringable $message, array $context = []): void {
            $this->logged[] = [(string) $message, $context];
        });

        return new FeedbackSpamRejectLogger($logger, new KeyedHash(self::SECRET));
    }

    private function userWithId(int $id): User
    {
        $user = new User();
        new \ReflectionProperty(User::class, 'id')->setValue($user, $id);

        return $user;
    }
}
