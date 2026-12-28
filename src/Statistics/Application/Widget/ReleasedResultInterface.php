<?php

declare(strict_types=1);

namespace App\Statistics\Application\Widget;

/**
 * The part of a widget's result that the viewer may see. Only {@see WidgetResultGate} creates these results; a template
 * never receives the plugin's own result.
 */
interface ReleasedResultInterface
{
}
