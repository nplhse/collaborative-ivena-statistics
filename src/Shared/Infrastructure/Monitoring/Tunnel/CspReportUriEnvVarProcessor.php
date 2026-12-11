<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Monitoring\Tunnel;

use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;

/**
 * The CSP `report-uri` (#974): the application's own report endpoint while Sentry is used, nothing otherwise, so
 * browsers never send reports to Sentry directly. Used as %env(csp_report_uri:SENTRY_DSN)% in
 * config/packages/nelmio_security.yaml; Nelmio leaves the directive out when the value is empty.
 *
 * @psalm-suppress UnusedClass
 */
final class CspReportUriEnvVarProcessor implements EnvVarProcessorInterface
{
    public const string PREFIX = 'csp_report_uri';

    #[\Override]
    public function getEnv(string $prefix, string $name, \Closure $getEnv): string
    {
        $dsn = $getEnv($name);

        return SentryDsn::tryFrom(\is_string($dsn) ? $dsn : null) instanceof SentryDsn ? SentryTunnel::CSP_REPORT_PATH : '';
    }

    #[\Override]
    public static function getProvidedTypes(): array
    {
        return [self::PREFIX => 'string'];
    }
}
