<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Session;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Releases the session lock before the controller of a lazy frame runs (#2589, #2593).
 *
 * The file session handler locks the session for the whole request, so the parallel lazy frames of one page waited for
 * each other and one slow frame held up the others and the next page. A GET request with the `Turbo-Frame` header
 * saves the session once the firewall and the request listeners are done, which releases the lock. A later write in
 * the same request (a CSRF token of a form in the frame, the token of the firewall on the response) opens the session
 * again for a moment and is saved as usual, so nothing written is lost.
 *
 * @psalm-suppress UnusedClass Registered via #[AsEventListener].
 */
final class LazyFrameSessionReleaseListener
{
    #[AsEventListener(event: KernelEvents::CONTROLLER)]
    public function onKernelController(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->isMethod('GET') || !$request->headers->has('Turbo-Frame')) {
            return;
        }

        if ($request->hasSession() && $request->getSession()->isStarted()) {
            $request->getSession()->save();
        }
    }
}
