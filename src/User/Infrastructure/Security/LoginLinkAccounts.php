<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Security;

use App\User\Domain\Entity\User;
use App\User\Infrastructure\Repository\UserRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Security\Core\Signature\Exception\ExpiredSignatureException;
use Symfony\Component\Security\Core\Signature\Exception\InvalidSignatureException;
use Symfony\Component\Security\Core\Signature\SignatureHasher;

/**
 * The accounts behind the login link (#1355): who gets a link for an identifier, and whose link a confirmation page
 * shows.
 */
final readonly class LoginLinkAccounts
{
    /** Must match `login_link.signature_properties` in `config/packages/security.yaml`. */
    private const array SIGNATURE_PROPERTIES = ['email', 'password', 'loginLinkAllowed'];

    /** Must match the purpose of the firewall's login link signature hasher in SecurityBundle. */
    private const string SIGNATURE_PURPOSE = 'login_link';

    public function __construct(
        private UserRepository $userRepository,
        private PropertyAccessorInterface $propertyAccessor,
        #[Autowire(param: 'kernel.secret')]
        private string $secret,
    ) {
    }

    /**
     * The account that gets a link for this identifier: enabled, verified and opted in. Same lookup as the password
     * login (`LoginFormAuthenticator`): an identifier with "@" is an email.
     */
    public function recipient(string $identifier): ?User
    {
        $user = str_contains($identifier, '@')
            ? $this->userRepository->findOneBy(['email' => mb_strtolower($identifier)])
            : $this->userRepository->findOneBy(['username' => $identifier]);

        return $user instanceof User && $user->isEnabled() && $user->isVerified() && $user->isLoginLinkAllowed() ? $user : null;
    }

    /**
     * The account behind a valid link, checked without using the link up, so the confirmation page can show its
     * avatar and display name: whoever holds a valid link can sign in anyway. Null for invalid or expired links.
     */
    public function ofValidLink(string $username, string $expires, string $hash): ?User
    {
        $user = $this->userRepository->findOneBy(['username' => $username]);
        if (!$user instanceof User || !ctype_digit($expires)) {
            return null;
        }

        try {
            new SignatureHasher($this->propertyAccessor, self::SIGNATURE_PROPERTIES, $this->secret, purpose: self::SIGNATURE_PURPOSE)
                ->verifySignatureHash($user, (int) $expires, $hash);
        } catch (InvalidSignatureException|ExpiredSignatureException) {
            return null;
        }

        return $user;
    }
}
