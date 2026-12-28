<?php

declare(strict_types=1);

namespace App\Tests\User\Integration\Infrastructure\Security\LoginLink;

use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use App\User\Infrastructure\Security\LoginLinkAccounts;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Http\LoginLink\LoginLinkHandlerInterface;

/**
 * Who gets a login link and whose link the confirmation page shows (#1355). Requesting and confirming a link over
 * HTTP is in `LoginLinkTest`; which account changes end open links is in `LoginLinkSignatureTest`.
 */
final class LoginLinkAccountsTest extends DatabaseKernelTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function identifiers(): iterable
    {
        yield 'email in any case' => ['Link-User@Example.TEST'];
        yield 'username' => ['link-user'];
    }

    #[DataProvider('identifiers')]
    public function testAnOptedInAccountGetsALink(string $identifier): void
    {
        $this->createUser();

        self::assertSame('link-user', $this->accounts()->recipient($identifier)?->getUserIdentifier());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function ineligibleAccounts(): iterable
    {
        yield 'unknown email' => [[], 'nobody@example.test'];
        yield 'not opted in' => [['loginLinkEnabled' => false], 'link-user@example.test'];
        yield 'unverified' => [['isVerified' => false], 'link-user@example.test'];
        yield 'disabled' => [['isEnabled' => false], 'link-user@example.test'];
        yield 'administrator' => [['roles' => [UserRole::USER, UserRole::ADMIN]], 'link-user@example.test'];
    }

    /**
     * @param array<string, mixed> $attributes
     */
    #[DataProvider('ineligibleAccounts')]
    public function testAnIneligibleAccountGetsNoLink(array $attributes, string $identifier): void
    {
        $this->createUser($attributes);

        self::assertNull($this->accounts()->recipient($identifier));
    }

    public function testAValidLinkShowsItsAccount(): void
    {
        $user = $this->createUser();
        self::getContainer()->get(RequestStack::class)->push(Request::create('/login'));
        $url = self::getContainer()->get(LoginLinkHandlerInterface::class)->createLoginLink($user)->getUrl();
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        self::assertIsString($query['expires'] ?? null);
        self::assertIsString($query['hash'] ?? null);

        self::assertSame($user->getId(), $this->accounts()->ofValidLink('link-user', $query['expires'], $query['hash'])?->getId());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function invalidLinks(): iterable
    {
        yield 'unknown user' => ['nobody', '9999999999', 'abc'];
        yield 'non-numeric expiry' => ['link-user', 'soon', 'abc'];
        yield 'wrong hash' => ['link-user', '9999999999', 'abc'];
    }

    #[DataProvider('invalidLinks')]
    public function testAnInvalidLinkShowsNoAccount(string $username, string $expires, string $hash): void
    {
        $this->createUser();

        self::assertNull($this->accounts()->ofValidLink($username, $expires, $hash));
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createUser(array $attributes = []): User
    {
        return UserFactory::new(array_merge([
            'username' => 'link-user',
            'email' => 'link-user@example.test',
            'isVerified' => true,
            'loginLinkEnabled' => true,
        ], $attributes))->create();
    }

    private function accounts(): LoginLinkAccounts
    {
        return self::getContainer()->get(LoginLinkAccounts::class);
    }
}
