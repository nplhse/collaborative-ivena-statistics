<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\DependencyInjection;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;

final class AppExtension extends Extension
{
    #[\Override]
    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new AppConfiguration();
        $config = $this->processConfiguration($configuration, $configs);

        // General settings
        $container->setParameter('app.title', $config['title']);
        $container->setParameter('app.short_title', $config['short_title']);
        $container->setParameter('app.blog.title', $config['blog']['title']);
        $container->setParameter('app.blog.description', $config['blog']['description']);
        $container->setParameter('app.content.default_locale', $config['content']['default_locale']);

        $metaConfig = $config['meta'];
        $container->setParameter('app.meta.copyright_start_year', $metaConfig['copyright_start_year']);
        $container->setParameter('app.meta.uberspace_credit', $metaConfig['uberspace_credit']);

        // Import settings
        $importConfig = $config['import'];
        $container->setParameter('app.import.reject_writer', $importConfig['reject_writer']);
        $container->setParameter('app.import.csv_reject_dir', $importConfig['csv_reject_dir']);
        foreach ($importConfig['raw_data_retention'] as $key => $value) {
            $container->setParameter('app.import.raw_data_retention.'.$key, $value);
        }
        foreach ($importConfig['cycle'] as $key => $value) {
            $container->setParameter('app.import.cycle.'.$key, $value);
        }

        // Registration settings
        $container->setParameter(
            'app.registration.blocked_email_domains',
            $config['registration']['blocked_email_domains'],
        );

        $container->setParameter('app.terms.version', $config['terms']['version']);

        $container->setParameter('app.security.two_factor.required_for_admins', $config['security']['two_factor']['required_for_admins']);

        $container->setParameter('app.security.account_lock.enabled', $config['security']['account_lock']['enabled']);

        $container->setParameter('app.research.vote_period_days', $config['research']['vote_period_days']);
        $container->setParameter('app.research.expect_read_only', $config['research']['expect_read_only']);
        $container->setParameter('app.analytics.raw_retention_days', $config['analytics']['raw_retention_days']);

        $container->setParameter('app.closure_volume.reference_weeks_before', $config['closure_volume']['reference_weeks_before']);
        $container->setParameter('app.closure_volume.reference_weeks_after', $config['closure_volume']['reference_weeks_after']);
        $container->setParameter('app.closure_volume.minimum_reference_slots', $config['closure_volume']['minimum_reference_slots']);

        $container->setParameter('app.job_runs', $config['job_runs']);
        $container->setParameter('app.job_runs_retention', $config['job_runs_retention']);
        $container->setParameter('app.messenger_monitoring.retention', $config['messenger_monitoring']['retention']);
        $container->setParameter('app.messenger_monitoring.health', $config['messenger_monitoring']['health']);

        // Encounter upload file retention and data preparation tool (ADR 026)
        $container->setParameter('app.encounter.source_file_retention_days', $config['encounter']['source_file_retention_days']);
        $matchingConfig = $config['encounter']['matching'];
        $container->setParameter('app.encounter.matching.auto_accept_threshold', $matchingConfig['auto_accept_threshold']);
        $container->setParameter('app.encounter.matching.proposal_threshold', $matchingConfig['proposal_threshold']);
        $container->setParameter('app.encounter.matching.pass1', $matchingConfig['pass1']);
        $container->setParameter('app.encounter.matching.pass2', $matchingConfig['pass2']);
        $container->setParameter('app.encounter.matching.carry_over_retention_days', $matchingConfig['carry_over_retention_days']);
        $container->setParameter('app.encounter.validation.score_bands', $config['encounter']['validation']['score_bands']);
        $container->setParameter('app.encounter.validation.sample_size', $config['encounter']['validation']['sample_size']);
        $container->setParameter('app.encounter.plausibility.min_observations', $config['encounter']['plausibility']['min_observations']);
        $container->setParameter('app.encounter.plausibility.learning.smoothing', $config['encounter']['plausibility']['learning']['smoothing']);
        $container->setParameter('app.encounter.plausibility.learning.shrinkage', $config['encounter']['plausibility']['learning']['shrinkage']);
        $container->setParameter('app.encounter.plausibility.learning.fold', $config['encounter']['plausibility']['learning']['fold']);
        $dataPrepConfig = $config['encounter']['data_prep'];
        $container->setParameter('app.encounter.data_prep.version', $dataPrepConfig['version']);
        $container->setParameter('app.encounter.data_prep.min_version', $dataPrepConfig['min_version']);
        $container->setParameter('app.encounter.data_prep.released_at', $dataPrepConfig['released_at']);

        // Storage monitoring (ADR 017)
        $storageConfig = $config['storage'];
        $container->setParameter('app.storage.thresholds.notice_percent', $storageConfig['thresholds']['notice_percent']);
        $container->setParameter('app.storage.thresholds.warning_percent', $storageConfig['thresholds']['warning_percent']);
        $container->setParameter('app.storage.thresholds.critical_percent', $storageConfig['thresholds']['critical_percent']);
        $container->setParameter('app.storage.measurement_max_age_hours', $storageConfig['measurement_max_age_hours']);

        // Feedback spam settings
        $spamConfig = $config['feedback']['spam'];
        $container->setParameter('app.feedback.spam.min_submission_seconds', $spamConfig['min_submission_seconds']);
        $container->setParameter('app.feedback.spam.long_message_threshold', $spamConfig['long_message_threshold']);
        $container->setParameter('app.feedback.spam.max_message_length', $spamConfig['max_message_length']);
        $container->setParameter('app.feedback.spam.anonymous_threshold', $spamConfig['anonymous_threshold']);
        $container->setParameter('app.feedback.spam.authenticated_threshold', $spamConfig['authenticated_threshold']);
        $container->setParameter('app.feedback.spam.authenticated_score_bonus', $spamConfig['authenticated_score_bonus']);
        $container->setParameter('app.feedback.spam.keywords', $spamConfig['keywords']);
        $container->setParameter('app.feedback.spam.blocked_link_domains', $spamConfig['blocked_link_domains']);
        $container->setParameter('app.feedback.spam.patterns', $spamConfig['patterns']);
        $container->setParameter('app.feedback.spam.history_days', $spamConfig['history_days']);
        $container->setParameter('app.feedback.quarantine.retention_days', $config['feedback']['quarantine']['retention_days']);
    }
}
