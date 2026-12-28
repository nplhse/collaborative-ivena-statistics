<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Application\Catalog;

use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One active diagram or indicator of the MTS catalog: stable code, German name and the English name, if one is set.
 * As a message it is the English name in English, else the German name.
 */
final readonly class MtsCatalogEntry implements TranslatableInterface
{
    public function __construct(
        public string $code,
        public string $germanName,
        public ?string $englishName = null,
    ) {
    }

    #[\Override]
    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return null !== $this->englishName && str_starts_with($locale ?? $translator->getLocale(), 'en') ? $this->englishName : $this->germanName;
    }
}
