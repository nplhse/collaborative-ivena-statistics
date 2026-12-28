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

    public function testResolvesTheIdOfAnExistingUser(): void
    {
        $user = UserFactory::createOne(['username' => 'requeue-admin']);
        $resolver = $this->resolver();

        $userId = $resolver->resolve(' '.$user->getId().' ');

        self::assertSame($user->getId(), $userId);
    }

    public function testRejectsAnIdWithoutUser(): void
    {
        $user = UserFactory::createOne(['username' => 'requeue-admin']);
        $missing = (int) $user->getId() + 1000;
        $resolver = $this->resolver();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains(sprintf('No user found with ID %d.', $missing));

        $resolver->resolve((string) $missing);
    }

    #[DataProvider('valuesThatAreNoId')]
    public function testRejectsValuesThatAreNoId(string $value, string $expectedMessage): void
    {
        $resolver = $this->resolver();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($expectedMessage);

        $resolver->resolve($value);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function valuesThatAreNoId(): iterable
    {
        yield 'a username' => ['requeue-admin', '--notify-user expects the ID of a user, not "requeue-admin".'];
        yield 'empty' => ['  ', '--notify-user expects the ID of a user, not "".'];
        yield 'zero' => ['0', '--notify-user expects the ID of a user, not "0".'];
        yield 'negative' => ['-3', '--notify-user expects the ID of a user, not "-3".'];
    }

    private function resolver(): NotifyUserResolver
    {
        return self::getContainer()->get(NotifyUserResolver::class);
    }
}
