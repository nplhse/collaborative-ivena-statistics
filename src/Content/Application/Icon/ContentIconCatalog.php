<?php

declare(strict_types=1);

namespace App\Content\Application\Icon;

/**
 * The icons editors choose from for pages, help articles, highlight blocks and cards (#2569), grouped by category.
 *
 * Every icon is committed in `assets/icons/`; `IconFilesTest` fails when one is missing. Labels are translated as
 * `content_icon.category.<category>` and `content_icon.icon.<name>` in the domain `content`.
 */
final class ContentIconCatalog
{
    /** @var array<string, non-empty-list<string>> category => icon names */
    public const array ICONS = [
        'documents' => [
            'tabler:file-text',
            'tabler:file-description',
            'tabler:file-type-pdf',
            'tabler:file-spreadsheet',
            'tabler:files',
            'tabler:file-download',
            'tabler:file-import',
            'tabler:notes',
            'tabler:clipboard-list',
            'tabler:book',
            'tabler:books',
            'tabler:news',
            'tabler:article',
            'tabler:paperclip',
            'tabler:archive',
        ],
        'people' => [
            'tabler:user',
            'tabler:users',
            'tabler:users-group',
            'tabler:user-heart',
            'tabler:heart-handshake',
            'tabler:school',
            'tabler:id-badge-2',
        ],
        'medical' => [
            'tabler:stethoscope',
            'tabler:heartbeat',
            'tabler:ambulance',
            'tabler:helicopter',
            'tabler:first-aid-kit',
            'tabler:emergency-bed',
            'tabler:building-hospital',
            'tabler:bed',
            'tabler:pill',
            'tabler:vaccine',
            'tabler:virus',
            'tabler:brain',
            'tabler:lungs',
            'tabler:heart',
            'tabler:microscope',
        ],
        'places' => [
            'tabler:map-pin',
            'tabler:map',
            'tabler:building',
            'tabler:home',
            'tabler:world',
            'tabler:route',
            'tabler:compass',
        ],
        'time' => [
            'tabler:calendar',
            'tabler:calendar-event',
            'tabler:clock',
            'tabler:hourglass',
            'tabler:history',
        ],
        'communication' => [
            'tabler:mail',
            'tabler:message-circle',
            'tabler:messages',
            'tabler:phone',
            'tabler:speakerphone',
            'tabler:rss',
            'tabler:share',
            'tabler:link',
        ],
        'data' => [
            'tabler:chart-bar',
            'tabler:chart-line',
            'tabler:chart-area-line',
            'tabler:chart-pie',
            'tabler:chart-dots',
            'tabler:report-analytics',
            'tabler:presentation-analytics',
            'tabler:table',
            'tabler:database',
            'tabler:database-heart',
            'tabler:list-search',
            'tabler:list-details',
            'tabler:filter',
        ],
        'notices' => [
            'tabler:info-circle',
            'tabler:alert-triangle',
            'tabler:alert-circle',
            'tabler:help-circle',
            'tabler:bulb',
            'tabler:circle-check',
            'tabler:flag',
            'tabler:star',
            'tabler:shield-check',
            'tabler:lock',
        ],
        'project' => [
            'tabler:flask',
            'tabler:certificate',
            'tabler:award',
            'tabler:target',
            'tabler:rocket',
            'tabler:puzzle',
            'tabler:sparkles',
            'tabler:confetti',
            'tabler:tool',
            'tabler:free-rights',
        ],
    ];

    public static function contains(string $icon): bool
    {
        return array_any(self::ICONS, fn (array $icons): bool => \in_array($icon, $icons, true));
    }
}
