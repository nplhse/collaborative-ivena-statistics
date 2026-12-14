<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Infrastructure\Backup;

use App\Storage\Infrastructure\Backup\PostgresConnectionArguments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PostgresConnectionArgumentsTest extends TestCase
{
    private const string URL = 'postgresql://app:secret@db.example:5433/app?serverVersion=18&charset=utf8';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function targets(): iterable
    {
        yield 'host and port from the URL' => [self::URL, 'app_test on db.example:5433'];
        yield 'default port' => ['postgresql://app@db.example/app', 'app_test on db.example:5432'];
    }

    #[DataProvider('targets')]
    public function testDescribesTheTargetWithTheConnectedDatabase(string $url, string $expected): void
    {
        $arguments = PostgresConnectionArguments::fromUrl($url, 'app_test');

        $target = $arguments->target();

        self::assertSame($expected, $target);
    }

    public function testTheTargetLeavesOutThePassword(): void
    {
        $arguments = PostgresConnectionArguments::fromUrl(self::URL, 'app_test');

        $target = $arguments->target();

        self::assertStringNotContainsString('secret', $target);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function localArguments(): iterable
    {
        yield 'host, port and user' => [self::URL, ['--host=db.example', '--port=5433', '--username=app', '--dbname=app_test']];
        yield 'host only' => ['postgresql://db.example/app', ['--host=db.example', '--dbname=app_test']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('localArguments')]
    public function testLocalToolsConnectWithTheUrlAndTheConnectedDatabase(string $url, array $expected): void
    {
        $arguments = PostgresConnectionArguments::fromUrl($url, 'app_test');

        $local = $arguments->local();

        self::assertSame($expected, $local);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function dockerArguments(): iterable
    {
        yield 'user from the URL' => [self::URL, ['--username=app', '--dbname=app_test']];
        yield 'default user' => ['postgresql://db.example/app', ['--username=app', '--dbname=app_test']];
        yield 'other user' => ['postgresql://ivena@db.example/app', ['--username=ivena', '--dbname=app_test']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('dockerArguments')]
    public function testDockerToolsConnectThroughTheSocketWithUserAndDatabase(string $url, array $expected): void
    {
        $arguments = PostgresConnectionArguments::fromUrl($url, 'app_test');

        $docker = $arguments->docker();

        self::assertSame($expected, $docker);
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function passwords(): iterable
    {
        yield 'password' => [self::URL, ['PGPASSWORD' => 'secret']];
        yield 'empty password' => ['postgresql://app:@db.example/app', []];
        yield 'no password' => ['postgresql://app@db.example/app', []];
    }

    /**
     * @param array<string, string> $expected
     */
    #[DataProvider('passwords')]
    public function testThePasswordGoesIntoTheEnvironment(string $url, array $expected): void
    {
        $arguments = PostgresConnectionArguments::fromUrl($url, 'app_test');

        $environment = $arguments->passwordEnvironment();

        self::assertSame($expected, $environment);
    }

    public function testThePasswordIsNeverAnArgument(): void
    {
        $arguments = PostgresConnectionArguments::fromUrl(self::URL, 'app_test');

        $all = [...$arguments->local(), ...$arguments->docker()];

        self::assertStringNotContainsString('secret', implode(' ', $all));
    }
}
