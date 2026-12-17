<?php

declare(strict_types=1);

namespace App\Tests\Support\Security;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\TestBrowserToken;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Security\Core\Authentication\AuthenticationMethod;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * `KernelBrowser::loginUser()` records no authentication proof, so its session is never `IS_AUTHENTICATED_RECENTLY`
 * (#2455). This signs in as if the password was entered at the given time, by default the current (mocked) time.
 */
final class PasswordLogin
{
    public static function loginUser(KernelBrowser $client, UserInterface $user, ?\DateTimeImmutable $enteredAt = null): void
    {
        $token = new TestBrowserToken($user->getRoles(), $user, 'main');
        $token->setAuthenticationProofs([AuthenticationMethod::PASSWORD => ($enteredAt ?? Clock::get()->now())->getTimestamp()]);

        $client->loginUser($user, 'main', $token->getAttributes());
    }
}
