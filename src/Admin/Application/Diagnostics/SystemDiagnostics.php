<?php

declare(strict_types=1);

namespace App\Admin\Application\Diagnostics;

use App\Admin\Infrastructure\Diagnostics\DoctrineSchemaStatus;
use App\Admin\Infrastructure\Query\DatabaseDiagnosticsQuery;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The system diagnostics page (#2666): versions, PHP extensions and configuration, database, writable directories,
 * integrations and security (#2728), each line with a rating. It shows no secret: integrations only say whether they
 * are configured, and no DSN, host name, key or environment value is read into a line.
 */
final readonly class SystemDiagnostics
{
    /**
     * @param array<string, string> $directories the directories the application writes to, by the label key
     *                                           `diagnostics.label.directory.<key>`
     */
    public function __construct(
        private DatabaseDiagnosticsQuery $databaseQuery,
        private DoctrineSchemaStatus $schemaStatus,
        private SecurityDiagnostics $security,
        private ClockInterface $clock,
        #[Autowire(param: 'kernel.project_dir')]
        private string $projectDir,
        #[Autowire(param: 'app.core_dir')]
        private string $coreDir,
        #[Autowire(param: 'kernel.environment')]
        private string $environment,
        #[Autowire(param: 'kernel.debug')]
        private bool $debug,
        #[Autowire(param: 'app.version')]
        private string $appVersion,
        #[Autowire(param: 'app.imports_max_size')]
        private string $importsMaxSize,
        #[Autowire(param: 'app.mailer_dsn')]
        private string $mailerDsn,
        #[Autowire(env: 'SENTRY_DSN')]
        private string $sentryDsn,
        #[Autowire(env: 'OPENROUTESERVICE_API_KEY')]
        private string $openRouteServiceKey,
        #[Autowire([
            'cache' => '%kernel.cache_dir%',
            'logs' => '%kernel.logs_dir%',
            'imports' => '%app.imports_base_dir%',
            'media' => '%app.media_storage_dir%',
            'exports' => '%app.research.exports_dir%',
            'backups' => '%app.backup.directory%',
            'maintenance' => '%app.maintenance_flag_file%',
        ])]
        private array $directories,
    ) {
    }

    /**
     * The runtime first (versions, PHP configuration, extensions), then what the application works with (database,
     * security, integrations, directories); the page shows the two groups in two columns.
     *
     * @return list<DiagnosticSection>
     */
    public function sections(): array
    {
        $database = $this->databaseQuery->serverFacts();

        return [
            new DiagnosticSection('versions', $this->versions($database)),
            new DiagnosticSection('php', $this->phpConfiguration()),
            new DiagnosticSection('extensions', $this->extensions()),
            new DiagnosticSection('database', $this->database($database)),
            new DiagnosticSection('security', $this->security->items()),
            new DiagnosticSection('integrations', $this->integrations()),
            new DiagnosticSection('directories', $this->directories()),
        ];
    }

    /** The slow schema comparison, loaded by the page on its own. */
    public function schema(): DiagnosticItem
    {
        $changes = $this->schemaStatus->schemaChanges();

        return new DiagnosticItem(
            $this->label('database.schema'),
            0 === $changes
                ? $this->message('value.in_sync')
                : $this->message('value.schema_changes', ['count' => $changes]),
            DiagnosticRules::schemaChanges($changes),
        );
    }

    /**
     * @param array{version: string, time_zone: string, encoding: string, epoch: float}|null $database
     *
     * @return list<DiagnosticItem>
     */
    private function versions(?array $database): array
    {
        $revision = $this->revision();

        return [
            new DiagnosticItem($this->label('version.app'), $this->appVersion, DiagnosticStatus::Info),
            new DiagnosticItem($this->label('version.commit'), $revision ?? $this->message('value.not_available'), DiagnosticStatus::Info),
            new DiagnosticItem($this->label('version.php'), \sprintf('%s (%s)', \PHP_VERSION, \PHP_SAPI), DiagnosticStatus::Info),
            new DiagnosticItem($this->label('version.php_minimum'), $this->composer()['require']['php'] ?? '–', DiagnosticStatus::Info),
            new DiagnosticItem($this->label('version.symfony'), Kernel::VERSION, DiagnosticStatus::Info),
            null === $database
                ? new DiagnosticItem($this->label('version.postgresql'), $this->message('value.unreachable'), DiagnosticStatus::Error)
                : new DiagnosticItem($this->label('version.postgresql'), explode(' ', $database['version'])[0], DiagnosticStatus::Info),
        ];
    }

    /**
     * Every `ext-*` of `require` and `suggest` in composer.json, so the list follows the requirements (#2633, #2652).
     *
     * @return list<DiagnosticItem>
     */
    private function extensions(): array
    {
        $composer = $this->composer();
        $items = [];
        foreach (['require' => true, 'suggest' => false] as $part => $required) {
            foreach (array_keys($composer[$part] ?? []) as $package) {
                if (!str_starts_with($package, 'ext-')) {
                    continue;
                }
                $name = substr($package, 4);
                $loaded = \extension_loaded($name);
                $items[] = new DiagnosticItem(
                    $required ? $name : $this->message('extension.optional', ['name' => $name]),
                    $this->message($loaded ? 'value.loaded' : 'value.missing'),
                    DiagnosticRules::extension($loaded, $required),
                );
            }
        }

        $opcache = \function_exists('opcache_get_status') && false !== @opcache_get_status(false);
        $items[] = new DiagnosticItem('OPcache', $this->message($opcache ? 'value.enabled' : 'value.disabled'), DiagnosticRules::opcache($opcache, $this->environment));

        return $items;
    }

    /**
     * @return list<DiagnosticItem>
     */
    private function phpConfiguration(): array
    {
        $upload = (string) \ini_get('upload_max_filesize');
        $post = (string) \ini_get('post_max_size');
        $timeZone = \ini_get('date.timezone');

        return [
            new DiagnosticItem($this->label('php.imports_max_size'), $this->importsMaxSize, DiagnosticStatus::Info),
            new DiagnosticItem('upload_max_filesize', $upload, DiagnosticRules::uploadLimit($upload, $this->importsMaxSize)),
            new DiagnosticItem('post_max_size', $post, DiagnosticRules::uploadLimit($post, $this->importsMaxSize, zeroIsUnlimited: true)),
            new DiagnosticItem('memory_limit', \ini_get('memory_limit'), DiagnosticStatus::Info),
            new DiagnosticItem('max_execution_time', \ini_get('max_execution_time'), DiagnosticStatus::Info),
            new DiagnosticItem('date.timezone', '' === $timeZone ? $this->message('value.not_set') : $timeZone, DiagnosticStatus::Info),
            new DiagnosticItem('APP_ENV', $this->environment, DiagnosticStatus::Info),
            new DiagnosticItem('APP_DEBUG', $this->message($this->debug ? 'value.on' : 'value.off'), DiagnosticRules::debug($this->debug, $this->environment)),
        ];
    }

    /**
     * @param array{version: string, time_zone: string, encoding: string, epoch: float}|null $database
     *
     * @return list<DiagnosticItem>
     */
    private function database(?array $database): array
    {
        if (null === $database) {
            return [new DiagnosticItem($this->label('database.connection'), $this->message('value.unreachable'), DiagnosticStatus::Error)];
        }

        $skew = (float) $this->clock->now()->format('U.u') - $database['epoch'];
        $pending = $this->schemaStatus->pendingMigrations();

        return [
            new DiagnosticItem($this->label('database.connection'), $this->message('value.ok'), DiagnosticStatus::Ok),
            new DiagnosticItem($this->label('database.time_zone'), $database['time_zone'], DiagnosticStatus::Info),
            new DiagnosticItem($this->label('database.encoding'), $database['encoding'], DiagnosticStatus::Info),
            new DiagnosticItem($this->label('database.clock_skew'), $this->message('value.seconds', ['seconds' => round($skew, 1)]), DiagnosticRules::clockSkew($skew)),
            new DiagnosticItem($this->label('database.pending_migrations'), (string) $pending, DiagnosticRules::pendingMigrations($pending)),
        ];
    }

    /**
     * @return list<DiagnosticItem>
     */
    private function directories(): array
    {
        $items = [];
        foreach ($this->directories as $key => $path) {
            // The maintenance switch is a file; what matters is that its directory can take it.
            $directory = 'maintenance' === $key ? \dirname($path) : $path;
            $exists = is_dir($directory);
            $writable = $exists && is_writable($directory);
            $items[] = new DiagnosticItem(
                $this->label('directory.'.$key),
                $this->message(match (true) {
                    !$exists => 'value.not_created',
                    $writable => 'value.writable',
                    default => 'value.not_writable',
                }),
                DiagnosticRules::directory($exists, $writable),
            );
        }

        return $items;
    }

    /**
     * @return list<DiagnosticItem>
     */
    private function integrations(): array
    {
        $configured = [
            'mailer' => !str_starts_with($this->mailerDsn, 'null://'),
            'sentry' => '' !== trim($this->sentryDsn),
            'openrouteservice' => '' !== trim($this->openRouteServiceKey),
        ];

        $items = [];
        foreach ($configured as $key => $isConfigured) {
            $items[] = new DiagnosticItem(
                $this->label('integration.'.$key),
                $this->message($isConfigured ? 'value.configured' : 'value.not_configured'),
                DiagnosticStatus::Info,
            );
        }

        return $items;
    }

    /** The commit Deployer writes into the release (`REVISION`); missing outside a deployed release. */
    private function revision(): ?string
    {
        $file = $this->projectDir.'/REVISION';
        if (!is_file($file)) {
            return null;
        }

        $revision = trim((string) file_get_contents($file));

        return '' === $revision ? null : substr($revision, 0, 12);
    }

    /**
     * @return array{require?: array<string, string>, suggest?: array<string, string>}
     */
    private function composer(): array
    {
        /** @var array{require?: array<string, string>, suggest?: array<string, string>} $composer */
        $composer = json_decode((string) file_get_contents($this->coreDir.'/composer.json'), true, flags: \JSON_THROW_ON_ERROR);

        return $composer;
    }

    private function label(string $key): TranslatableMessage
    {
        return $this->message('label.'.$key);
    }

    /**
     * @param array<string, int|float|string> $parameters
     */
    private function message(string $key, array $parameters = []): TranslatableMessage
    {
        return new TranslatableMessage('diagnostics.'.$key, $parameters, 'admin');
    }
}
