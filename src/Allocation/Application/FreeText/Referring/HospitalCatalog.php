<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Referring;

/**
 * The catalog hospitals as the referring hospital strategies see them (ADR 054, section 7): the significant words of
 * each name and the place of each address. Built once per run from `HospitalCatalogReaderInterface`.
 */
final readonly class HospitalCatalog
{
    /**
     * Words of hospital names that name no particular hospital; they never count for a name match.
     */
    public const array GENERIC_NAME_WORDS = [
        'klinikum', 'klinik', 'kliniken', 'krankenhaus', 'krankenhäuser', 'gmbh', 'ggmbh', 'sankt', 'main', 'hospital',
        'zentrum', 'medizinisches', 'universitätsklinikum', 'uniklinik', 'klinikverbund', 'kreisklinik',
        'kreiskrankenhaus', 'städtisches', 'städtische', 'evangelisches', 'katholisches', 'akademisches',
        'lehrkrankenhaus', 'standort', 'haus', 'marien', 'elisabeth', 'josef',
    ];

    /** Shortest word that counts for a name match. */
    private const int MIN_NAME_WORD_LENGTH = 4;

    /** Shortest word that counts for a place. */
    private const int MIN_PLACE_WORD_LENGTH = 3;

    /** Words of a place that do not tell places apart. */
    private const array GENERIC_PLACE_WORDS = ['bad', 'sankt'];

    /** @var array<string, list<int>> hospital ids by name word */
    private array $hospitalsByNameWord;

    /** @var array<string, list<int>> hospital ids by place */
    private array $hospitalsByPlace;

    /** @var array<string, list<string>> places by word of the place */
    private array $placesByWord;

    /**
     * @param list<array{id: int, name: string, city: string|null}> $hospitals
     */
    public function __construct(array $hospitals)
    {
        $byNameWord = [];
        $byPlace = [];
        $placesByWord = [];

        foreach ($hospitals as $hospital) {
            foreach ($this->nameWords($hospital['name']) as $word) {
                $byNameWord[$word][] = $hospital['id'];
            }

            $place = self::place($hospital['city'] ?? '');
            if (null === $place) {
                continue;
            }

            $byPlace[$place][] = $hospital['id'];
            foreach ($this->placeWords($place) as $word) {
                if (!\in_array($place, $placesByWord[$word] ?? [], true)) {
                    $placesByWord[$word][] = $place;
                }
            }
        }

        $this->hospitalsByNameWord = $byNameWord;
        $this->hospitalsByPlace = $byPlace;
        $this->placesByWord = $placesByWord;
    }

    /**
     * The hospital whose name holds a word of the term that occurs in no other name. Null when no such word exists
     * or when such words point to different hospitals.
     */
    public function hospitalByName(string $term): ?int
    {
        $found = [];
        foreach ($this->nameWords($term) as $word) {
            $ids = $this->hospitalsByNameWord[$word] ?? [];
            if (1 === \count($ids)) {
                $found[$ids[0]] = true;
            }
        }

        return 1 === \count($found) ? array_key_first($found) : null;
    }

    /**
     * The one place a word of the term names; null when the words name no place or several.
     */
    public function placeOf(string $term): ?string
    {
        $found = [];
        foreach ($this->placeWords($term) as $word) {
            foreach ($this->placesByWord[$word] ?? [] as $place) {
                $found[$place] = true;
            }
        }

        return 1 === \count($found) ? array_key_first($found) : null;
    }

    /**
     * @return list<int> the hospitals whose address lies in the place
     */
    public function hospitalsAt(string $place): array
    {
        return $this->hospitalsByPlace[self::place($place) ?? ''] ?? [];
    }

    /**
     * The place of an address city, without additions such as "am Main", "an der Lahn", "in Hessen" or "(Oder)",
     * in lower case; null for an empty city.
     */
    public static function place(string $city): ?string
    {
        $place = mb_strtolower(trim($city));
        $place = (string) preg_replace('/\s*\(.*$|\s+(?:am|an\s+der|an\s+dem|in|im|vor\s+der|ob\s+der)\s+.*$/u', '', $place);
        $place = trim((string) preg_replace('/[\s.]+/u', ' ', $place));

        return '' === $place ? null : $place;
    }

    /**
     * @return list<string>
     */
    private function nameWords(string $text): array
    {
        preg_match_all('/\p{L}+/u', mb_strtolower($text), $matches);

        return array_values(array_unique(array_filter(
            $matches[0],
            static fn (string $word): bool => mb_strlen($word) >= self::MIN_NAME_WORD_LENGTH && !\in_array($word, self::GENERIC_NAME_WORDS, true),
        )));
    }

    /**
     * @return list<string>
     */
    private function placeWords(string $text): array
    {
        preg_match_all('/\p{L}+(?:-\p{L}+)*/u', mb_strtolower($text), $matches);

        return array_values(array_unique(array_filter(
            $matches[0],
            static fn (string $word): bool => mb_strlen($word) >= self::MIN_PLACE_WORD_LENGTH && !\in_array($word, self::GENERIC_PLACE_WORDS, true),
        )));
    }
}
