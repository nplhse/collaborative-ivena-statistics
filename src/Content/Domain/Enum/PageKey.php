<?php

declare(strict_types=1);

namespace App\Content\Domain\Enum;

enum PageKey: string
{
    case Imprint = 'imprint';
    case Privacy = 'privacy';
    case Terms = 'terms';
    case About = 'about';
    case Features = 'features';
    case Faq = 'faq';
    case Help = 'help';
    /** The public start page at `/` (#433). */
    case Home = 'home';

    public function translationKey(): string
    {
        return 'page.key.'.$this->value;
    }

    public function navIcon(): string
    {
        return match ($this) {
            self::About => 'tabler:users-group',
            self::Features => 'tabler:sparkles',
            self::Faq => 'tabler:info-square-rounded',
            self::Help => 'tabler:book',
            self::Home => 'tabler:home',
            default => 'tabler:file-text',
        };
    }
}
