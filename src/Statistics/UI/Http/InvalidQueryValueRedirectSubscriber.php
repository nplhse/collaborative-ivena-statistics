<?php

declare(strict_types=1);

namespace App\Statistics\UI\Http;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Invalid filter values on statistics pages fall back silently (#1796).
 *
 * A query value Symfony cannot read as a string, such as `?period[]=x`, makes `InputBag` throw a
 * {@see BadRequestException} ("400 Bad Request"). On statistics pages the request is sent again without its non-scalar
 * values, so the page shows its defaults instead. Requests that already hold only scalar values keep the error, so
 * this cannot loop; numeric values are read with `StatisticsQueryValue` instead.
 *
 * @psalm-suppress UnusedClass
 */
final readonly class InvalidQueryValueRedirectSubscriber
{
    private const string STATISTICS_CONTROLLER_PREFIX = 'App\\Statistics\\';
    private const string STATISTICS_PATH_PREFIX = '/statistics/';

    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 16)]
    public function onKernelException(ExceptionEvent $event): void
    {
        $throwable = $event->getThrowable();
        // HttpKernel wraps the InputBag exception in a BadRequestHttpException before this event.
        $invalidInput = $throwable instanceof BadRequestException
            || ($throwable instanceof BadRequestHttpException && $throwable->getPrevious() instanceof BadRequestException);
        if (!$event->isMainRequest() || !$invalidInput) {
            return;
        }

        $request = $event->getRequest();
        if (!\in_array($request->getMethod(), [Request::METHOD_GET, Request::METHOD_HEAD], true) || !$this->isStatisticsPage($request)) {
            return;
        }

        $query = $request->query->all();
        $scalarQuery = array_filter($query, \is_scalar(...));
        if (\count($scalarQuery) === \count($query)) {
            return;
        }

        $queryString = http_build_query($scalarQuery);
        $event->setResponse(new RedirectResponse(
            $request->getBaseUrl().$request->getPathInfo().('' === $queryString ? '' : '?'.$queryString),
        ));
    }

    private function isStatisticsPage(Request $request): bool
    {
        $controller = $request->attributes->get('_controller');
        if (\is_string($controller) && str_starts_with($controller, self::STATISTICS_CONTROLLER_PREFIX)) {
            return true;
        }

        return str_starts_with($request->getPathInfo(), self::STATISTICS_PATH_PREFIX);
    }
}
