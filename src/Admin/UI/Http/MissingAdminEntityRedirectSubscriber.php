<?php

declare(strict_types=1);

namespace App\Admin\UI\Http;

use EasyCorp\Bundle\EasyAdminBundle\Config\Option\EA;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Router\AdminRouteGeneratorInterface;
use EasyCorp\Bundle\EasyAdminBundle\Exception\EntityNotFoundException;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminRouteGenerator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * An admin URL of an entity that no longer exists (an old link to a deleted account, hospital, import …) is an expected
 * outcome, not a defect (#2439). For every CRUD controller, EasyAdmin's EntityNotFoundException leads back to the list
 * of that CRUD with a flash message, or to the 404 page when the list cannot be resolved.
 *
 * Runs before Sentry's error listener (priority 128): the redirect ends the exception event, and the 404 fallback is a
 * NotFoundHttpException, which config/packages/sentry.yaml ignores. Either way no Sentry error is recorded.
 *
 * @psalm-suppress UnusedClass
 */
final readonly class MissingAdminEntityRedirectSubscriber
{
    private const string INDEX_ACTION = 'index';

    public function __construct(
        #[Autowire(service: AdminRouteGenerator::class)]
        private AdminRouteGeneratorInterface $adminRouteGenerator,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 160)]
    public function onKernelException(ExceptionEvent $event): void
    {
        $missingEntity = $event->getThrowable();
        if (!$missingEntity instanceof EntityNotFoundException) {
            return;
        }

        $request = $event->getRequest();
        $indexUrl = $this->indexUrl(
            $request->attributes->get(EA::DASHBOARD_CONTROLLER_FQCN),
            $request->attributes->get(EA::CRUD_CONTROLLER_FQCN),
        );
        $session = $request->hasSession() ? $request->getSession() : null;

        if (!$event->isMainRequest() || null === $indexUrl || !$session instanceof FlashBagAwareSessionInterface) {
            $event->setThrowable(new NotFoundHttpException('The admin entry does not exist (any more).', $missingEntity));

            return;
        }

        $session->getFlashBag()->add('warning', new TranslatableMessage('flash.admin.entity_not_found', domain: 'admin'));
        $event->setResponse(new RedirectResponse($indexUrl));
    }

    private function indexUrl(mixed $dashboardFqcn, mixed $crudControllerFqcn): ?string
    {
        if (!\is_string($dashboardFqcn) || !\is_string($crudControllerFqcn)) {
            return null;
        }

        $routeName = $this->adminRouteGenerator->findRouteName($dashboardFqcn, $crudControllerFqcn, self::INDEX_ACTION);

        return null === $routeName ? null : $this->urlGenerator->generate($routeName);
    }
}
