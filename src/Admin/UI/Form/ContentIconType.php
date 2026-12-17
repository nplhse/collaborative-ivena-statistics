<?php

declare(strict_types=1);

namespace App\Admin\UI\Form;

use App\Content\Application\Icon\ContentIconCatalog;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\UX\Icons\Exception\IconNotFoundException;
use Symfony\UX\Icons\IconRendererInterface;

/**
 * An icon of page content, chosen from {@see ContentIconCatalog} in a select with a preview (#2569).
 *
 * The value stays the icon name as a string. A stored icon outside the catalog is shown as the first option, so
 * saving the form without touching the field keeps it. Its preview is shown when it is installed, otherwise a "?";
 * whether it exists is checked by the existing validation (`KnownIcon`, `PageContentBlockErrors`).
 *
 * @extends AbstractType<string|null>
 */
final class ContentIconType extends AbstractType
{
    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly IconRendererInterface $iconRenderer,
    ) {
    }

    #[\Override]
    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        $value = \is_string($view->vars['value'] ?? null) ? $view->vars['value'] : '';

        $groups = [];
        foreach (ContentIconCatalog::ICONS as $category => $icons) {
            foreach ($icons as $icon) {
                $name = substr($icon, (int) strpos($icon, ':') + 1);
                $groups[$category][] = [
                    'value' => $icon,
                    'name' => $name,
                    'preview' => $this->urlGenerator->generate('admin_content_icon', ['icon' => $icon]),
                ];
            }
        }

        $view->vars['icon_groups'] = $groups;
        $view->vars['current_outside_catalog'] = '' !== $value && !ContentIconCatalog::contains($value);
        $view->vars['current_preview'] = '' !== $value && $this->isInstalled($value)
            ? $this->urlGenerator->generate('admin_content_icon', ['icon' => $value])
            : null;
    }

    private function isInstalled(string $icon): bool
    {
        try {
            $this->iconRenderer->renderIcon($icon);
        } catch (IconNotFoundException) {
            return false;
        }

        return true;
    }

    #[\Override]
    public function getParent(): string
    {
        return TextType::class;
    }

    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'content_icon';
    }
}
