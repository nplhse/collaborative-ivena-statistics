<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Application\RateLimit;

use App\Shared\Application\Privacy\KeyedHash;
use App\Shared\Application\RateLimit\ClientRateLimit;
use App\Shared\Infrastructure\Monitoring\Metrics\OperationalMetrics;
use App\Shared\Infrastructure\Monitoring\Sentry\SentryMonitoringSettings;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class ClientRateLimitTest extends TestCase
{
    private const string SECRET = 'test-secret';

    public function testAcceptIpAllowsUntilLimitThenRejects(): void
    {
        $factory = $this->createFactory(limit: 3);
        $request = Request::create('/register', Request::METHOD_POST, server: ['REMOTE_ADDR' => '203.0.113.10']);

        self::assertTrue($this->clientRateLimit()->acceptIp($factory, 'register', $request));
        self::assertTrue($this->clientRateLimit()->acceptIp($factory, 'register', $request));
        self::assertTrue($this->clientRateLimit()->acceptIp($factory, 'register', $request));
        self::assertFalse($this->clientRateLimit()->acceptIp($factory, 'register', $request));
    }

    public function testAcceptUserAndIpUsesSeparateBucketsPerUser(): void
    {
        $factory = $this->createFactory(limit: 1);
        $request = Request::create('/import/new', Request::METHOD_POST, server: ['REMOTE_ADDR' => '203.0.113.20']);

        self::assertTrue($this->clientRateLimit()->acceptUserAndIp($factory, 'import_create', '1', $request));
        self::assertFalse($this->clientRateLimit()->acceptUserAndIp($factory, 'import_create', '1', $request));
        self::assertTrue($this->clientRateLimit()->acceptUserAndIp($factory, 'import_create', '2', $request));
    }

    /** #1982: the keys hold keyed hashes, neither the IP address nor its reversible sha1(). */
    public function testKeysHoldKeyedHashesOnly(): void
    {
        $storage = new InMemoryStorage();
        $factory = $this->createFactory(limit: 5, storage: $storage);
        $request = Request::create('/import/new', Request::METHOD_POST, server: ['REMOTE_ADDR' => '203.0.113.30']);

        $this->clientRateLimit()->acceptIp($factory, 'register', $request);
        $this->clientRateLimit()->acceptUserAndIp($factory, 'import_create', '7', $request);

        $keys = implode("\n", array_keys((array) new \ReflectionProperty(InMemoryStorage::class, 'buckets')->getValue($storage)));
        self::assertStringNotContainsString('203.0.113.30', $keys);
        self::assertStringNotContainsString(sha1('203.0.113.30'), $keys);
        self::assertStringContainsString('register_'.hash_hmac('sha256', 'ip:203.0.113.30', self::SECRET), $keys);
        self::assertStringContainsString(\sprintf(
            'import_create_%s_%s',
            hash_hmac('sha256', 'user:7', self::SECRET),
            hash_hmac('sha256', 'ip:203.0.113.30', self::SECRET),
        ), $keys);
    }

    public function testARefusalCountsUnderTheBucketNameOnly(): void
    {
        $sent = [];
        $metrics = new OperationalMetrics(
            new SentryMonitoringSettings('https://key@o1.ingest.de.sentry.io/2'),
            new NullLogger(),
            static function (string $type, string $name, int|float $value, array $attributes) use (&$sent): void {
                $sent[] = [$name, $attributes];
            },
        );
        $limit = new ClientRateLimit(new KeyedHash(self::SECRET), $metrics);
        $factory = $this->createFactory(limit: 1);
        $request = Request::create('/register', Request::METHOD_POST, server: ['REMOTE_ADDR' => '203.0.113.40']);

        $limit->acceptIp($factory, 'register', $request);
        $limit->acceptIp($factory, 'register', $request);

        self::assertSame([['security.rate_limited', ['limiter' => 'register']]], $sent, 'only the refusal, without IP or key');
    }

    private function clientRateLimit(): ClientRateLimit
    {
        return new ClientRateLimit(new KeyedHash(self::SECRET));
    }

    private function createFactory(int $limit, InMemoryStorage $storage = new InMemoryStorage()): RateLimiterFactory
    {
        return new RateLimiterFactory([
            'id' => 'sec007_test',
            'policy' => 'fixed_window',
            'limit' => $limit,
            'interval' => '1 hour',
        ], $storage);
    }
}
