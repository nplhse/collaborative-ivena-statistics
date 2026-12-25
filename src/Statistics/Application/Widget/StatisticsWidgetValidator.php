<?php

declare(strict_types=1);

namespace App\Statistics\Application\Widget;

use App\Statistics\Application\FactSource\EncounterFactSourceValidator;
use App\Statistics\Contract\Widget\StatisticsWidget;
use App\Statistics\Contract\Widget\StatisticsWidgetProviderInterface;
use App\Statistics\Contract\Widget\WidgetForm;

/**
 * Checks the widgets of the plugins (ADR 059, "Lifecycle, performance and validation"). The keys follow the rules of
 * the encounter fact sources.
 */
final class StatisticsWidgetValidator
{
    private const string TEMPLATE = '#^@[A-Za-z0-9]+/.+\.html\.twig$#';

    /**
     * @param list<class-string<StatisticsWidgetProviderInterface>> $providers
     * @param list<string>                                          $pluginKeys the keys of the registered plugin bundles
     *
     * @return list<string> one message per problem
     */
    public static function problems(array $providers, array $pluginKeys): array
    {
        $problems = [];
        $providerByPlugin = [];
        foreach ($providers as $provider) {
            $pluginKey = $provider::pluginKey();
            if (!\in_array($pluginKey, $pluginKeys, true)) {
                $problems[] = \sprintf('Statistics widget provider %s: no registered plugin bundle has the key "%s".', $provider, $pluginKey);
            }
            if (isset($providerByPlugin[$pluginKey])) {
                $problems[] = \sprintf('Plugin "%s" has more than one statistics widget provider: %s, %s.', $pluginKey, $providerByPlugin[$pluginKey], $provider);
            }
            $providerByPlugin[$pluginKey] = $provider;

            $keys = [];
            foreach ($provider::widgets() as $widget) {
                $name = \sprintf('Statistics widget "%s" of plugin "%s" (%s)', $widget->key, $pluginKey, $provider);
                if (1 !== preg_match('/^'.preg_quote($pluginKey, '/').'\.'.EncounterFactSourceValidator::NAME.'$/', $widget->key)) {
                    $problems[] = \sprintf('%s: the key must be "%s.<name>" with a lowercase name.', $name, $pluginKey);
                }
                if (isset($keys[$widget->key])) {
                    $problems[] = \sprintf('%s: the key is declared twice.', $name);
                }
                $keys[$widget->key] = true;

                if (null !== $widget->template && 1 !== preg_match(self::TEMPLATE, $widget->template)) {
                    $problems[] = \sprintf('%s: the template "%s" is not a namespaced HTML template.', $name, $widget->template);
                }
                $problems = [...$problems, ...self::bucketProblems($name, $widget)];
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private static function bucketProblems(string $name, StatisticsWidget $widget): array
    {
        if (WidgetForm::Distribution !== $widget->form) {
            return [] === $widget->buckets ? [] : [\sprintf('%s: only a distribution has buckets.', $name)];
        }

        $problems = [];
        if ([] === $widget->buckets) {
            $problems[] = \sprintf('%s: the distribution has no buckets.', $name);
        }
        if (null === $widget->template) {
            $problems[] = \sprintf('%s: a distribution needs a template.', $name);
        }

        $keys = [];
        foreach ($widget->buckets as $bucket) {
            if (1 !== preg_match(EncounterFactSourceValidator::BUCKET_KEY, $bucket->key)) {
                $problems[] = \sprintf('%s: the bucket key "%s" is invalid.', $name, $bucket->key);
            }
            if (isset($keys[$bucket->key])) {
                $problems[] = \sprintf('%s: the bucket "%s" is listed twice.', $name, $bucket->key);
            }
            $keys[$bucket->key] = true;
        }

        return $problems;
    }
}
