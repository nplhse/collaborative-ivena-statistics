<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Application\Privacy;

use App\Shared\Application\Privacy\KeyedHash;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(KeyedHash::class)]
final class KeyedHashTest extends TestCase
{
    public function testAnIpBecomesAnHmacOfPurposeAndValue(): void
    {
        $hash = new KeyedHash('test-secret')->ofIp('203.0.113.10');

        self::assertSame(hash_hmac('sha256', 'ip:203.0.113.10', 'test-secret'), $hash);
        self::assertNotSame(sha1('203.0.113.10'), $hash);
    }

    public function testTheSameValueGivesTheSameHash(): void
    {
        $keyedHash = new KeyedHash('test-secret');

        self::assertSame($keyedHash->ofIp('203.0.113.10'), $keyedHash->ofIp('203.0.113.10'));
    }

    public function testPurposeAndSecretChangeTheHash(): void
    {
        $keyedHash = new KeyedHash('test-secret');

        self::assertNotSame($keyedHash->of('email', '203.0.113.10'), $keyedHash->ofIp('203.0.113.10'));
        self::assertNotSame(new KeyedHash('other-secret')->ofIp('203.0.113.10'), $keyedHash->ofIp('203.0.113.10'));
    }

    public function testAMissingValueIsHashedAsUnknown(): void
    {
        self::assertSame(hash_hmac('sha256', 'ip:unknown', 'test-secret'), new KeyedHash('test-secret')->ofIp(null));
    }
}
