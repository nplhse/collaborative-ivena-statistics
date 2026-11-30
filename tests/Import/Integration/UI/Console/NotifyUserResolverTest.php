<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\UI\Console;

use App\Import\UI\Console\NotifyUserResolver;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;

final class NotifyUserResolverTest extends DatabaseKernelTestCase
{
    public function testWithoutTheOptionThereIsNoUser(): void
    {
        $resolver = $this->resolver();

        $userId = $resolver->resolve(null);

        self::assertNull($userId);
    }

    public function testResolvesTheUsernameToTheUserId(): void
    {
        $user = UserFactory::createOne(['username' => 'requeue-admin']);
        $resolver = $this->resolver();

        $userId = $resolver->resolve(' requeue-admin ');

        self::assertSame($user->getId(), $userId);
    }

    #[DataProvider('unknownUsernames')]
    public function testRejectsAUsernameWithoutUser(string $username, string $expectedMessage): void
    {
        UserFactory::createOne(['username' => 'requeue-admin']);
        $resolver = $this->resolver();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        $resolver->resolve($username);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unknownUsernames(): iterable
    {
        yield 'an unknown username' => ['nobody', 'No user found with username "nobody".'];
        yield 'an empty username' => ['  ', 'No user found with username "".'];
    }

    private function resolver(): NotifyUserResolver
    {
        return self::getContainer()->get(NotifyUserResolver::class);
    }
}
