<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig\Components;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

#[AsTwigComponent(name: 'Breadcrumbs', template: '@Shared/components/Breadcrumbs.html.twig')]
final class Breadcrumbs
{
    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @var list<array{label:string|TranslatableInterface, path?:string, icon?:string, label_params?:array<string, mixed>, label_domain?:string, translatable?:bool, translatable_object?:bool}>
     */
    public array $items = [];

    /**
     * @return list<array{label:string|TranslatableInterface, path?:string, icon?:string, label_params?:array<string, mixed>, label_domain?:string, translatable?:bool, translatable_object?:bool}>
     */
    public function getFullItems(): array
    {
        $items = array_merge([
            [
                'label' => 'link.home',
                'label_domain' => 'shared',
                'path' => $this->urlGenerator->generate('app_default'),
                'icon' => 'tabler:home',
            ],
        ], $this->items);

        return array_map(
            $this->normalizeItem(...),
            $items,
        );
    }

    /**
     * @param array{label:string|TranslatableInterface, path?:string, icon?:string, label_params?:array<string, mixed>, label_domain?:string, translatable?:bool, translatable_object?:bool} $item
     *
     * @return array{label:string|TranslatableInterface, path?:string, icon?:string, label_params?:array<string, mixed>, label_domain?:string, translatable?:bool, translatable_object?:bool}
     */
    private function normalizeItem(array $item): array
    {
        // #1141: a t(...) label carries its own key, parameters and domain; it is translated as it is.
        if ($item['label'] instanceof TranslatableInterface) {
            $item['translatable_object'] = true;

            return $item;
        }

        // An explicit domain always means a translation key; only labels without one are guessed (#1086).
        if (!isset($item['translatable']) && !isset($item['label_domain']) && !$this->looksLikeTranslationKey($item['label'])) {
            $item['translatable'] = false;
        }

        $item['label_domain'] ??= $this->resolveLabelDomain($item['label']);

        return $item;
    }

    private function looksLikeTranslationKey(string $label): bool
    {
        if (!str_contains($label, '.')) {
            return false;
        }

        return array_any([
            'action.',
            'admin.',
            'allocation.',
            'blog.',
            'confirm.',
            'content.',
            'cookie.',
            'dashboard.',
            'email.',
            'engagement.',
            'error.',
            'feedback.',
            'field.',
            'flash.',
            'help.',
            'import.',
            'indication.',
            'label.',
            'link.',
            'locale.',
            'menu.',
            'monthly_reminder.',
            'onboarding.',
            'public.',
            'sitemap.',
            'stats.',
            'statistics.',
            'text.',
            'title.',
            'validation.',
        ], fn (string $prefix): bool => str_starts_with($label, $prefix));
    }

    private function resolveLabelDomain(string $label): string
    {
        if (str_starts_with($label, 'link.') || str_starts_with($label, 'sitemap.') || str_starts_with($label, 'cookie.')) {
            return 'shared';
        }

        if (str_starts_with($label, 'stats.') || str_starts_with($label, 'statistics.')) {
            return 'statistics';
        }

        if (str_starts_with($label, 'title.import.')) {
            return 'import';
        }

        if (str_starts_with($label, 'title.settings') || str_starts_with($label, 'title.user.')) {
            return 'user';
        }

        foreach ([
            'blog.',
            'dashboard.',
            'public.',
            'error.blog.',
            'flash.blog.',
            'title.blog',
        ] as $prefix) {
            if (str_starts_with($label, $prefix)) {
                return 'content';
            }
        }

        foreach ([
            'title.indication.',
            'title.indication_group.',
            'title.allocation.',
            'title.explore',
            'title.hospital',
            'title.mci_case.',
            'title.secondary_transport.',
            'title.hospitals.',
            'title.department.',
            'title.speciality.',
            'title.assignment.',
            'title.occasion.',
            'title.state.',
            'title.infection.',
            'title.glossary.',
            'title.dispatch_area.',
        ] as $prefix) {
            if (str_starts_with($label, $prefix)) {
                return 'allocation';
            }
        }

        return 'messages';
    }
}
