<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Locale;

use App\Shared\Application\Locale\LocaleResolver;
use App\User\Domain\Entity\User;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * Sets the request locale in two steps (#2443). Before Symfony's locale listeners (priorities 16 and 15) hand the
 * locale to the translator, it is resolved from the cookie or `Accept-Language` (priority 20). The firewall
 * (priority 8) loads the signed-in user from the session only afterwards, so the stored account locale is applied
 * in a second step right after the firewall (priority 7), which also switches the translator and the other
 * locale-aware services. Listeners that render pages later (maintenance page, terms, two-factor) see the final locale.
 *
 * @psalm-suppress UnusedClass
 */
final readonly class LocaleRequestSubscriber
{
    public function __construct(
        private LocaleResolver $localeResolver,
        private TokenStorageInterface $tokenStorage,
        private LocaleSwitcher $localeSwitcher,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 20)]
    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $request->setLocale($this->localeResolver->resolve($request, $this->currentUser()));
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 7)]
    public function onAuthenticatedRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        // Reading the token starts the session, so it is read only when the visitor already has one (#1570) and
        // never on stateless routes (CSP reports, media files), where using the session is an error.
        if (!$event->isMainRequest() || !$request->hasPreviousSession() || $request->attributes->getBoolean('_stateless')) {
            return;
        }

        // Without a stored account locale the first step already resolved the same cookie or browser locale.
        $user = $this->currentUser();
        if (!$user instanceof User || !$user->hasExplicitLocale()) {
            return;
        }

        $locale = $this->localeResolver->resolve($request, $user);
        if ($locale === $request->getLocale()) {
            return;
        }

        $request->setLocale($locale);
        $this->localeSwitcher->setLocale($locale);
    }

    private function currentUser(): ?User
    {
        $token = $this->tokenStorage->getToken();
        if (!$token instanceof TokenInterface) {
            return null;
        }

        $user = $token->getUser();

        return $user instanceof User ? $user : null;
    }
}
