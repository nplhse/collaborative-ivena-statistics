<?php

declare(strict_types=1);

namespace Deployer;

require 'recipe/symfony.php';
require 'contrib/cachetool.php';

set('repository', 'https://github.com/nplhse/collaborative-ivena-statistics.git');
set('writable_mode', 'chmod');
set('env', [
    'APP_ENV' => 'prod',
    'APP_DEBUG' => '0',
]);

set('messenger_systemd_service', 'messenger.service');
set('messenger_restart_on_deploy', true);

set('cachetool_args', '--web --web-path={{deploy_path}}/current/public --web-url={{web_url}}');

// Releases kept on the server: the current one and one to roll back to (`dep rollback`). Deployer's default is 10.
set('keep_releases', 2);

desc('Point Uberspace u8 DocumentRoot symlinks at current/public');
task('deploy:uberspace:webroot', function () {
    if (!test('command -v uberspace >/dev/null 2>&1')) {
        return;
    }

    $deployPath = get('deploy_path');
    $domain = parse_url(get('web_url'), PHP_URL_HOST) ?: '';
    $linkNames = array_values(array_unique(array_filter(['html', $domain])));

    foreach ($linkNames as $linkName) {
        $linkPath = $deployPath.'/'.$linkName;
        $before = trim(run('if [ -L '.escapeshellarg($linkPath).' ]; then readlink '.escapeshellarg($linkPath).'; elif [ -e '.escapeshellarg($linkPath).' ]; then echo directory; else echo missing; fi'));
        if ('current/public' === $before) {
            continue;
        }

        run('cd '.escapeshellarg($deployPath).' && rm -f html/nocontent.html 2>/dev/null || true');
        run('cd '.escapeshellarg($deployPath).' && if [ -d '.escapeshellarg($linkName).' ] && [ ! -L '.escapeshellarg($linkName).' ]; then rm -rf '.escapeshellarg($linkName).'; fi');
        run('cd '.escapeshellarg($deployPath).' && ln -sfn current/public '.escapeshellarg($linkName));
    }
});

add('shared_files', [
    '.env.local',
]);
add('shared_dirs', [
    'var/imports',
    // Reference catalog packages (ADR 020): an export must survive the next deploy.
    'var/reference',
    'var/geo/hospital-isochrones',
    // Media storage (ADR 039).
    'var/media',
    // Archives of data extract exports (ADR 045): downloadable for seven days, across deploys.
    'var/research/exports',
    // Maintenance flag (#1680, ADR 046): the old and the new release must see the same switch.
    'var/maintenance',
]);
add('writable_dirs', [
    'var/imports',
    'var/reference',
    'var/geo/hospital-isochrones',
    'var/media',
    'var/research/exports',
    'var/maintenance',
]);

/*
 * For security reasons we're importing a local hosts.yaml file that includes
 * hostnames etc. for our deployments.
 * For details see: https://deployer.org/docs/8.x/hosts#yaml-inventory
 */
import('hosts.yaml');

desc('Compile asset map for production');
task('deploy:assets', function () {
    run('cd {{release_or_current_path}} && {{bin/console}} asset-map:compile {{console_options}}');
});

desc('Warm up Symfony cache');
task('deploy:cache:warmup', function () {
    run('cd {{release_or_current_path}} && {{bin/console}} cache:warmup {{console_options}}');
});

after('deploy:vendors', 'deploy:assets');
after('deploy:assets', 'deploy:cache:warmup');

// Through systemd: the unit has Restart=always, so messenger:stop-workers would bring the old worker back after
// a few seconds, while the migrations run.
desc('Stop the Messenger systemd user service before the migrations');
task('messenger:stop', function () {
    if (!get('messenger_restart_on_deploy')) {
        return;
    }
    if (!has('previous_release')) {
        writeln('<comment>No previous release; skipping messenger:stop</comment>');

        return;
    }
    run('systemctl --user stop '.escapeshellarg(get('messenger_systemd_service')));
    set('messenger_stopped_by_deploy', true);
});

desc('Restart Messenger systemd user service');
task('messenger:restart', function () {
    if (!get('messenger_restart_on_deploy')) {
        return;
    }
    $service = get('messenger_systemd_service');
    run('systemctl --user restart '.escapeshellarg($service));
});

desc('Start the Messenger worker again when a failed deploy had stopped it');
task('messenger:restart-after-failure', function () {
    if (!get('messenger_stopped_by_deploy', false)) {
        return;
    }
    invoke('messenger:restart');
});

// Every release starts with an empty var/cache (#3205). Only queues the work; the worker of the new release computes it.
desc('Queue the warming of the default statistics views');
task('statistics:warm-caches', function () {
    run('cd {{release_or_current_path}} && {{bin/console}} app:statistics:warm-caches --apply {{console_options}}');
});

// Maintenance mode (#1680, ADR 046): on before the migrations, off after the switch to the new release.
// `dep deploy -o keep_maintenance=true` keeps it on for one-time commands; switch it off with `dep maintenance:off`.
// A failed deploy leaves it on: the old release then keeps users away from a half-migrated schema.
set('keep_maintenance', false);

desc('Switch the maintenance mode on: only administrators can use the application');
task('maintenance:on', function () {
    run('cd {{release_or_current_path}} && {{bin/console}} app:maintenance on {{console_options}}');
    set('maintenance_switched_on_by_deploy', true);
});

desc('Switch the maintenance mode to read-only: administrators can read but not change anything');
task('maintenance:read-only', function () {
    run('cd {{release_or_current_path}} && {{bin/console}} app:maintenance read-only {{console_options}}');
    set('maintenance_switched_on_by_deploy', true);
});

desc('Switch the maintenance mode off');
task('maintenance:off', function () {
    run('cd {{release_or_current_path}} && {{bin/console}} app:maintenance off {{console_options}}');
});

desc('Switch the maintenance mode off after the deploy, unless -o keep_maintenance=true');
task('maintenance:off-after-deploy', function () {
    if (filter_var(get('keep_maintenance'), \FILTER_VALIDATE_BOOL)) {
        warning('Maintenance mode stays on. Run the one-time commands, check the application, then: dep maintenance:off');

        return;
    }
    invoke('maintenance:off');
});

desc('Point out that a failed deploy left the maintenance mode on');
task('maintenance:report-after-failure', function () {
    if (!get('maintenance_switched_on_by_deploy', false)) {
        return;
    }
    warning('The deploy failed and the maintenance mode stays on. Fix and deploy again, or switch it off: dep maintenance:off');
});

// Column privileges of the export role (#1636, ADR 049): after the migrations, so that new tables and columns stay
// closed and allowlist changes apply. Without RESEARCH_DATABASE_URL the command does nothing.
desc('Limit the export role of data extract requests to the allowlisted columns');
task('research:grant-export-access', function () {
    run('cd {{release_or_current_path}} && {{bin/console}} app:research:grant-export-access --apply {{console_options}}');
});

// After the migrations, because a plugin with new migrations is a problem (#3107). Also stores the plugin keys and the
// data tables of each plugin.
desc('Check the installed plugins and store their data tables');
task('plugin:status', function () {
    run('cd {{release_or_current_path}} && {{bin/console}} app:plugin:status --strict {{console_options}}');
});

desc('Reset OPcache after deploy');
task('deploy:cache:opcache', function () {
    if (test('command -v uberspace >/dev/null 2>&1')) {
        run('uberspace web php reload');

        return;
    }

    invoke('cachetool:clear:opcache');
});

/*
 * Sentry release and deploy (#974, docs/05-operations/upgrading.md): after a successful deploy, the release gets
 * its commit and a deploy with start and end time, so Sentry can tell which deploy brought an issue. Runs on the
 * machine that deploys, with the token from its environment; the token never reaches the server. Without
 * SENTRY_AUTH_TOKEN, SENTRY_ORG and SENTRY_PROJECT the task does nothing, and a failure only warns: marking a release
 * never fails a deploy.
 */
desc('Remember when the deploy started, for the Sentry deploy');
task('sentry:deploy-started', function () {
    set('sentry_deploy_started', date(DATE_ATOM));
});

desc('Mark the release and the deploy in Sentry');
task('sentry:release', function () {
    $org = (string) getenv('SENTRY_ORG');
    $project = (string) getenv('SENTRY_PROJECT');
    if ('' === (string) getenv('SENTRY_AUTH_TOKEN') || '' === $org || '' === $project) {
        info('Sentry release skipped: set SENTRY_AUTH_TOKEN, SENTRY_ORG and SENTRY_PROJECT on the deploying machine.');

        return;
    }

    try {
        $sharedEnv = static fn (string $name): string => trim(run(sprintf(
            "grep -E '^%s=' {{deploy_path}}/shared/.env.local 2>/dev/null | tail -n 1 | cut -d= -f2- | tr -d \"\\\"'\" || true",
            $name,
        )));
        // The release the application reports: SENTRY_RELEASE, else App\Kernel::APP_VERSION (config/packages/sentry.yaml).
        $version = $sharedEnv('SENTRY_RELEASE');
        if ('' === $version) {
            $version = trim(run("cd {{release_or_current_path}} && grep -oE \"APP_VERSION = '[^']+'\" src/Kernel.php | cut -d\"'\" -f2"));
        }
        $environment = $sharedEnv('SENTRY_ENVIRONMENT') ?: 'prod';
        $commit = trim(run('cd {{release_or_current_path}} && cat REVISION 2>/dev/null || true'));
        $repository = preg_replace('#^https://github\.com/|\.git$#', '', (string) get('repository'));

        $api = rtrim((string) (getenv('SENTRY_URL') ?: 'https://sentry.io'), '/').'/api/0/organizations/'.rawurlencode($org);
        $post = static fn (string $url, array $body): string => runLocally(sprintf(
            'curl --silent --show-error --fail-with-body --max-time 20 -X POST -H "Authorization: Bearer $SENTRY_AUTH_TOKEN" -H "Content-Type: application/json" --data %s %s',
            escapeshellarg(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
            escapeshellarg($url),
        ));

        $release = ['version' => $version, 'projects' => [$project]];
        if ('' !== $commit) {
            // Needs the GitHub integration of the Sentry organization for this repository.
            $release['refs'] = [['repository' => $repository, 'commit' => $commit]];
        }
        $post($api.'/releases/', $release);
        $post($api.'/releases/'.rawurlencode($version).'/deploys/', [
            'environment' => $environment,
            'dateStarted' => get('sentry_deploy_started', date(DATE_ATOM)),
            'dateFinished' => date(DATE_ATOM),
        ]);
        info(sprintf('Sentry: release %s deployed to %s.', $version, $environment));
    } catch (\Throwable $e) {
        warning('Sentry release not marked: '.$e->getMessage());
    }
});

// Attach tasks from recipes& contrib to default workflow
after('deploy:symlink', 'deploy:uberspace:webroot');
after('deploy:uberspace:webroot', 'deploy:cache:opcache');

before('deploy:publish', 'database:migrate');
before('database:migrate', 'messenger:stop');
before('database:migrate', 'maintenance:on');
after('database:migrate', 'research:grant-export-access');
after('research:grant-export-access', 'plugin:status');
after('deploy:publish', 'messenger:restart');
after('deploy:publish', 'statistics:warm-caches');
after('deploy:publish', 'maintenance:off-after-deploy');
after('deploy:info', 'sentry:deploy-started');
after('deploy:publish', 'sentry:release');

after('deploy:failed', 'messenger:restart-after-failure');
after('deploy:failed', 'maintenance:report-after-failure');
after('deploy:failed', 'deploy:unlock');
