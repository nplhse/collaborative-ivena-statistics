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
                $problems = [...$problems, ...self::formProblems($name, $widget), ...self::limitProblems($name, $widget)];
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private static function formProblems(string $name, StatisticsWidget $widget): array
    {
        if (\in_array($widget->form, [WidgetForm::Figure, WidgetForm::Statistic], true)) {
            $problems = [] === $widget->buckets ? [] : [\sprintf('%s: the form "%s" has no buckets.', $name, $widget->form->value)];
            if (null !== $widget->template) {
                $problems[] = \sprintf('%s: the form "%s" takes no template, the application renders its card.', $name, $widget->form->value);
            }

            return $problems;
        }

        $problems = [];
        if ([] === $widget->buckets && WidgetForm::Ranking !== $widget->form) {
            $problems[] = \sprintf('%s: the form "%s" needs buckets.', $name, $widget->form->value);
        }
        if (null === $widget->template) {
            $problems[] = \sprintf('%s: the form "%s" needs a template.', $name, $widget->form->value);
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

    /**
     * @return list<string>
     */
    private static function limitProblems(string $name, StatisticsWidget $widget): array
    {
        if (WidgetForm::Ranking !== $widget->form) {
            return null === $widget->limit ? [] : [\sprintf('%s: only a ranking has a limit.', $name)];
        }

        return null === $widget->limit || $widget->limit < 1 ? [\sprintf('%s: a ranking needs a limit of at least 1.', $name)] : [];
    }
}
