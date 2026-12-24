<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

use App\Shared\Domain\DatabaseId;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Answers 404 when an id in the path is above DatabaseId::MAX, like for any other id without a record (#3156).
 * Runs after the firewall (priority 8), so a protected path still leads to the sign-in first.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 5)]
final readonly class DatabaseIdRouteListener
{
    public function __invoke(RequestEvent $event): void
    {
        $parameters = $event->getRequest()->attributes->get('_route_params');
        if (!\is_array($parameters)) {
            return;
        }

        foreach ($parameters as $name => $value) {
            if (1 === preg_match('/^(?:id|\w+Id|shortName)$/', (string) $name) && DatabaseId::exceedsRange($value)) {
                throw new NotFoundHttpException('The id is out of range.');
            }
        }
    }
}
