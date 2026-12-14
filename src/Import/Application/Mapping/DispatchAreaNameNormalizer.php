<?php

declare(strict_types=1);

namespace App\Import\Application\Mapping;

final class DispatchAreaNameNormalizer
{
    /**
     * Districts whose Leitstelle is a dispatch area of its own next to the city of the same name (#2109). For these
     * the `Kreis` prefix or suffix is part of the name: "Leitstelle Kreis Offenbach" → "Kreis Offenbach", while
     * "Leitstelle Offenbach" stays "Offenbach". Kassel is one Leitstelle for city and district and is not listed.
     *
     * @var array<string, string> name without the district word => dispatch area name of the district
     */
    private const array SEPARATE_DISTRICTS = [
        'Offenbach' => 'Kreis Offenbach',
    ];

    /** @var list<string> longest first */
    private const array PREFIXES = [
        'Kommunale Regionalleitstelle',
        'Integrierte Leitstelle',
        'Zentrale Leitstelle',
        'Regionalleitstelle',
        'Leitstelle',
        'Landkreis',
        'Kreis',
    ];

    public function normalize(?string $value): ?string
    {
        if (null === $value) {
            return null;
        }

        $value = str_replace("\u{00A0}", ' ', $value);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        $value = trim($value);
        $value = preg_replace('/^_+/u', '', $value) ?? $value;
        $value = trim($value);
        if ('' === $value) {
            return null;
        }

        $value = preg_replace('/\s*\(.+$/u', '', $value) ?? $value;
        $value = trim($value);
        $namesDistrict = 1 === preg_match('/(^|[\s-])(Land)?kreis($|\s)/ui', $value);

        foreach (self::PREFIXES as $prefix) {
            $pattern = '/^'.preg_quote($prefix, '/').'\s+/ui';
            $stripped = preg_replace($pattern, '', $value);
            if (null !== $stripped && $stripped !== $value) {
                $value = trim($stripped);
            }
        }

        $value = preg_replace('/\s*-\s*Kreis$/u', '', $value) ?? $value;
        $value = preg_replace('/\s*Kreis$/u', '', $value) ?? $value;
        $value = trim($value);

        $value = preg_replace('/\s+Führungsstab$/ui', '', $value) ?? $value;
        $value = trim($value);
        if ('' === $value) {
            return null;
        }

        $knownTypos = [
            'Groá-Gerau' => 'Groß-Gerau',
        ];

        $value = $knownTypos[$value] ?? $value;

        return $namesDistrict && isset(self::SEPARATE_DISTRICTS[$value]) ? self::SEPARATE_DISTRICTS[$value] : $value;
    }
}
