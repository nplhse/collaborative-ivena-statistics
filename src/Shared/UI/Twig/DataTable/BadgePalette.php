<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig\DataTable;

use Symfony\Component\Translation\TranslatableMessage;

final class BadgePalette
{
    private const string FALLBACK_BADGE_CLASS = 'bg-secondary text-secondary-fg';

    /**
     * @var array<string, array<int|string, array<string, mixed>>>
     */
    private const array PALETTES = [
        'hospital_location' => [
            'Urban' => ['presentation' => 'property', 'icon' => 'tabler:building-skyscraper', 'label' => 'hospital.badge.location.Urban', 'domain' => 'allocation'],
            'Mixed' => ['presentation' => 'property', 'icon' => 'tabler:building-community', 'label' => 'hospital.badge.location.Mixed', 'domain' => 'allocation'],
            'Rural' => ['presentation' => 'property', 'icon' => 'tabler:tractor', 'label' => 'hospital.badge.location.Rural', 'domain' => 'allocation'],
        ],
        'hospital_tier' => [
            'Basic' => ['presentation' => 'property', 'level' => 1, 'label' => 'hospital.badge.tier.Basic', 'domain' => 'allocation'],
            'Extended' => ['presentation' => 'property', 'level' => 2, 'label' => 'hospital.badge.tier.Extended', 'domain' => 'allocation'],
            'Full' => ['presentation' => 'property', 'level' => 3, 'label' => 'hospital.badge.tier.Full', 'domain' => 'allocation'],
        ],
        'hospital_size' => [
            'Small' => ['presentation' => 'property', 'level' => 1, 'label' => 'hospital.badge.size.Small', 'domain' => 'allocation'],
            'Medium' => ['presentation' => 'property', 'level' => 2, 'label' => 'hospital.badge.size.Medium', 'domain' => 'allocation'],
            'Large' => ['presentation' => 'property', 'level' => 3, 'label' => 'hospital.badge.size.Large', 'domain' => 'allocation'],
        ],
        'allocation_urgency' => [
            '1' => ['class' => 'badge-urgency-1', 'label' => 'allocation.urgency.1', 'domain' => 'allocation'],
            '2' => ['class' => 'badge-urgency-2', 'label' => 'allocation.urgency.2', 'domain' => 'allocation'],
            '3' => ['class' => 'badge-urgency-3', 'label' => 'allocation.urgency.3', 'domain' => 'allocation'],
        ],
        'allocation_urgency_code' => [
            '1' => ['class' => 'badge-urgency-1', 'label' => 'label.urgency.code.emergency', 'domain' => 'messages', 'full' => 'label.urgency.emergency'],
            '2' => ['class' => 'badge-urgency-2', 'label' => 'label.urgency.code.inpatient', 'domain' => 'messages', 'full' => 'label.urgency.inpatient'],
            '3' => ['class' => 'badge-urgency-3', 'label' => 'label.urgency.code.outpatient', 'domain' => 'messages', 'full' => 'label.urgency.outpatient'],
        ],
        'closure_care_level' => [
            'emergency' => ['class' => 'badge-urgency-1-lt'],
            'inpatient' => ['class' => 'badge-urgency-2-lt'],
            'outpatient' => ['class' => 'badge-urgency-3-lt'],
            'other' => ['class' => 'bg-secondary-lt text-secondary'],
        ],
        'closure_reason' => [
            'emergency_department_overload' => ['class' => 'bg-secondary-lt text-secondary'],
            'no_bed_capacity' => ['class' => 'bg-gray-lt text-gray'],
            'technical_fault' => ['class' => 'bg-dark-lt text-dark'],
            'operating_room_notice' => ['class' => 'bg-gray-dark-lt text-gray-dark'],
            'not_specified' => ['class' => 'bg-gray-muted-lt text-secondary'],
        ],
        'import_type' => [
            'Allocation' => [
                'presentation' => 'status',
                'statusColor' => 'blue',
                'label' => 'import.type.label.allocation',
                'domain' => 'import',
            ],
            'Closure' => [
                'presentation' => 'status',
                'statusColor' => 'purple',
                'label' => 'import.type.label.closure',
                'domain' => 'import',
            ],
            'Encounter' => [
                'presentation' => 'status',
                'statusColor' => 'teal',
                'label' => 'import.type.label.encounter',
                'domain' => 'import',
            ],
        ],
        'import_status' => [
            'Pending' => [
                'presentation' => 'status',
                'statusColor' => 'dark',
                'icon' => 'tabler:clock',
                'label' => 'import.status.label.pending',
                'domain' => 'import',
            ],
            'Running' => [
                'presentation' => 'status',
                'statusColor' => 'lime',
                'animatedDot' => true,
                'label' => 'import.status.label.running',
                'domain' => 'import',
            ],
            'Completed' => [
                'presentation' => 'status',
                'statusColor' => 'green',
                'icon' => 'tabler:circle-check',
                'label' => 'import.status.label.completed',
                'domain' => 'import',
            ],
            'Failed' => [
                'presentation' => 'status',
                'statusColor' => 'red',
                'icon' => 'tabler:alert-triangle',
                'label' => 'import.status.label.failed',
                'domain' => 'import',
            ],
            'Cancelled' => [
                'presentation' => 'status',
                'statusColor' => 'orange',
                'icon' => 'tabler:circle-x',
                'label' => 'import.status.label.cancelled',
                'domain' => 'import',
            ],
            'Partial' => [
                'presentation' => 'status',
                'statusColor' => 'yellow',
                'icon' => 'tabler:circle-half',
                'label' => 'import.status.label.partial',
                'domain' => 'import',
            ],
        ],
    ];

    public function resolve(?string $palette, mixed $value): BadgeView
    {
        $key = $this->normalizeValue($value);
        $entry = $this->entryFor($palette, $key);
        $label = $this->labelFrom($entry, $key);
        $presentationRaw = $this->stringFrom($entry, 'presentation') ?? '';
        $presentation = BadgePresentation::tryFrom($presentationRaw) ?? BadgePresentation::Badge;

        if (BadgePresentation::Status === $presentation) {
            $statusColor = $this->stringFrom($entry, 'statusColor') ?? 'secondary';

            return new BadgeView(
                label: $label,
                cssClass: 'status status-'.$statusColor,
                presentation: BadgePresentation::Status,
                statusColor: $statusColor,
                icon: $this->stringFrom($entry, 'icon'),
                animatedDot: true === ($entry['animatedDot'] ?? false),
            );
        }

        if (BadgePresentation::Property === $presentation) {
            $level = $entry['level'] ?? null;

            return new BadgeView(
                label: $label,
                cssClass: '',
                presentation: BadgePresentation::Property,
                icon: $this->stringFrom($entry, 'icon'),
                level: \is_int($level) ? $level : null,
            );
        }

        return new BadgeView(
            label: $label,
            cssClass: $this->stringFrom($entry, 'class') ?? self::FALLBACK_BADGE_CLASS,
            fullLabel: isset($entry['full']) ? $this->labelFrom(['label' => $entry['full'], 'domain' => $entry['domain'] ?? null], $key) : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function entryFor(?string $palette, string $key): array
    {
        if (null === $palette || !isset(self::PALETTES[$palette][$key])) {
            return [];
        }

        return self::PALETTES[$palette][$key];
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function labelFrom(array $entry, string $key): string|TranslatableMessage
    {
        $label = $this->stringFrom($entry, 'label') ?? $key;
        $domain = $this->stringFrom($entry, 'domain');

        return null === $domain ? $label : new TranslatableMessage($label, domain: $domain);
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function stringFrom(array $entry, string $name): ?string
    {
        $value = $entry[$name] ?? null;

        return \is_string($value) ? $value : null;
    }

    private function normalizeValue(mixed $value): string
    {
        if ($value instanceof \BackedEnum) {
            return (string) $value->value;
        }

        if (\is_int($value) || \is_float($value)) {
            return (string) $value;
        }

        if (\is_string($value)) {
            return $value;
        }

        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        return '';
    }
}
