<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig\Components;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * Breadcrumb trail below the page header (#1141).
 *
 * A label is either a {@see TranslatableInterface} — in templates `t('key', {}, 'domain')` — which is translated with
 * its own parameters and domain, or a plain string, which is printed as it is and never translated.
 */
#[AsTwigComponent(name: 'Breadcrumbs', template: '@Shared/components/Breadcrumbs.html.twig')]
final class Breadcrumbs
{
    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @var list<array{label: string|TranslatableInterface, path?: string, icon?: string}>
     */
    public array $items = [];

    /**
     * Items with the home link first and every label as display text.
     *
     * @return list<array{label: string, path?: string, icon?: string}>
     */
    public function getFullItems(): array
    {
        $items = [
            [
                'label' => new TranslatableMessage('link.home', [], 'shared'),
                'path' => $this->urlGenerator->generate('app_default'),
                'icon' => 'tabler:home',
            ],
            ...$this->items,
        ];

        return array_map(function (array $item): array {
            $label = $item['label'];
            $item['label'] = $label instanceof TranslatableInterface ? $label->trans($this->translator) : $label;

            return $item;
        }, $items);
    }

    /**
     * The nearest linked item before the current page: the target of the back link on phones (#954).
     *
     * @return array{label: string, path: string, icon?: string}|null
     */
    public function getParentItem(): ?array
    {
        $items = $this->getFullItems();
        array_pop($items);

        foreach (array_reverse($items) as $item) {
            if (isset($item['path'])) {
                return $item;
            }
        }

        return null;
    }
}
