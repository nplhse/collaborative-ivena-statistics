<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Mail;

use App\Shared\Infrastructure\Mail\LocalMailCatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocalMailCatcherTest extends TestCase
{
    #[DataProvider('dsns')]
    public function testReceivesOnlyTheLoopbackSmtpDsn(string $dsn, bool $expected): void
    {
        $receives = LocalMailCatcher::receives($dsn);

        self::assertSame($expected, $receives);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function dsns(): iterable
    {
        yield 'loopback smtp' => ['smtp://127.0.0.1:1025', true];
        yield 'null transport' => ['null://null', false];
        yield 'remote smtp' => ['smtp://mail.example.org:1025', false];
    }

    public function testIsReachableWhileSomethingListensOnLoopback(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($server);

        try {
            self::assertTrue(new LocalMailCatcher($this->port($server))->isReachable());
        } finally {
            fclose($server);
        }
    }

    public function testIsNotReachableWhenNothingListens(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($server);
        $port = $this->port($server);
        fclose($server);

        self::assertFalse(new LocalMailCatcher($port)->isReachable());
    }

    /**
     * @param resource $server
     */
    private function port($server): int
    {
        $name = (string) stream_socket_get_name($server, false);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }
}
