<?php

declare(strict_types=1);

namespace App\Statistics\Contract\Widget;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Supplies the widgets of a plugin for the statistics overview (ADR 059, #2844). A plugin has at most one provider. The
 * definitions are static, so the core validates them when the container is built.
 */
#[AutoconfigureTag(self::TAG)]
interface StatisticsWidgetProviderInterface
{
    public const string TAG = 'app.statistics.widget_provider';

    /** The key of the plugin bundle that supplies the widgets. */
    public static function pluginKey(): string;

    /**
     * @return list<StatisticsWidget> in display order
     */
    public static function widgets(): array;

    /**
     * The result of one widget for a scope and a period, in the form the widget declares. The core has checked the
     * widget's policy before, and applies the privacy rules to the result.
     *
     * @return WidgetResultInterface|null null when there is no data to show; the widget is then left out
     */
    public function result(string $widgetKey, WidgetQuery $query): ?WidgetResultInterface;
}
