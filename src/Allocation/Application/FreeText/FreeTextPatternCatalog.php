<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText;

/**
 * Patterns of the aggregate-only free-text evaluation (#1571, decision D9). Every pattern is matched
 * case-insensitively against `allocation.notes` in the database; only counts leave the database.
 *
 * The lists are deliberately broad: they estimate how often something occurs, they do not extract it. Definitions
 * and known over-matches: docs/04-features/allocation/free-text-evaluation.md.
 */
final class FreeTextPatternCatalog
{
    /**
     * EMS radio call sign such as `3-82-1`, `3/82/1` or `3 82 1`, optionally after a prefix (`Florian <place>`, `RTW`,
     * `NEF`, …). Capture groups: 1 prefix, 2 first group, 3 first separator, 4 middle group, 5 second separator,
     * 6 last group. Digits directly before or after (also across one separator) rule a match out, so that longer
     * digit sequences such as phone numbers do not count.
     */
    public const string CALL_SIGN_REGEX = '(?:\m(florian\s+[^\s0-9]+(?:\s+[^\s0-9]+)?|rtw|nef|ktw|naw|itw|rth|christoph)[\s:.-]*)?'
        .'(?<![0-9])(?<![0-9][-/ ])'
        .'([0-9]{1,2})(\s*[-/]\s*|\s+)([0-9]{1,3})(\s*[-/]\s*|\s+)([0-9]{1,2})'
        .'(?!\s*[-/]?\s*[0-9])';

    /** Prefix keys in display order; `none` for a call sign without prefix. */
    public const array CALL_SIGN_PREFIXES = ['none', 'florian', 'rtw', 'nef', 'ktw', 'naw', 'itw', 'rth'];

    /** Separator variants of a call sign; `mixed` when both separators differ. */
    public const array CALL_SIGN_SEPARATORS = ['dash', 'slash', 'space', 'mixed'];

    /**
     * Length buckets of a filled free text in characters, as [label, min, max]. 255 is the column length:
     * a text of exactly 255 characters was probably cut off.
     *
     * @var list<array{string, int, int}>
     */
    public const array LENGTH_BUCKETS = [
        ['1-10', 1, 10],
        ['11-25', 11, 25],
        ['26-50', 26, 50],
        ['51-100', 51, 100],
        ['101-200', 101, 200],
        ['201-254', 201, 254],
        ['255 (max)', 255, 255],
    ];

    /**
     * @return list<FreeTextPattern>
     */
    public static function patterns(): array
    {
        return [...self::candidateFacts(), ...self::personalData()];
    }

    /**
     * Candidate facts with analytical value: resources, transport and handover details, reasons for the request.
     *
     * @return list<FreeTextPattern>
     */
    public static function candidateFacts(): array
    {
        $fact = FreeTextPatternCategory::CANDIDATE_FACT;

        return [
            new FreeTextPattern('emergency_physician', $fact, 'Emergency physician or physician vehicle (NA, Notarzt, NEF, NAW)', '\m(na|nef|naw)\M|\mnot(ä|Ä|a)rzt'),
            new FreeTextPattern('air_rescue', $fact, 'Air rescue (RTH, ITH, Christoph, Hubschrauber)', '\m(rth|ith|heli)\M|\m(christoph|hubschrauber)'),
            new FreeTextPattern('intensive_transport', $fact, 'Intensive care transport (ITW, Intensivtransport)', '\mitw\M|\m(intensivtransport|intensivverlegung)'),
            new FreeTextPattern('pre_alert', $fact, 'Pre-alert of the arrival (Voranmeldung, vorab, angekündigt)', '\m(voranmeld|vorank(ü|Ü)ndig|vorab|angek(ü|Ü)ndigt|avisiert)'),
            new FreeTextPattern('resus_room', $fact, 'Resuscitation room (Schockraum)', '\m(schockraum|schock-raum)'),
            new FreeTextPattern('isolation', $fact, 'Isolation or infection (Isolation, MRSA, MRGN, VRE, COVID, Influenza, Noro)', '\m(mrsa|mrgn|[34]mrgn|vre)\M|\m(isol|infekt|covid|corona|influenza|grippe|noro)'),
            new FreeTextPattern('transfer', $fact, 'Transfer between hospitals (Verlegung, Rückverlegung, Sekundärtransport)', '\m(verleg|r(ü|Ü)ckverleg|zuverleg|sekund(ä|Ä)r)'),
            new FreeTextPattern('bed_capacity', $fact, 'Bed or capacity reference (Bettennachweis, Kapazität, Bett)', '\m(bettennachweis|kapazit(ä|Ä)t|bett\M|betten\M|intensivbett)'),
            new FreeTextPattern('accompanying_person', $fact, 'Accompanying person (Begleitung, Begleitperson)', '\m(begleit)'),
        ];
    }

    /**
     * Indicators of personal data. They must never be extracted; the evaluation only counts how often they occur.
     *
     * @return list<FreeTextPattern>
     */
    public static function personalData(): array
    {
        $personal = FreeTextPatternCategory::PERSONAL_DATA;

        return [
            new FreeTextPattern('date', $personal, 'Date with dots (DD.MM.YY or DD.MM.YYYY)', '(^|[^0-9])[0-3]?[0-9]\.[01]?[0-9]\.([0-9]{4}|[0-9]{2})([^0-9]|$)'),
            new FreeTextPattern('date_of_birth_keyword', $personal, 'Date of birth keyword (geb., geboren, Geburtsdatum, Jahrgang, Jg.)', '\m(geb|geboren|geburtsdatum|jahrgang|jg)\M'),
            new FreeTextPattern('phone_number', $personal, 'Phone number (+49 or a leading 0, then at least six digits, separators allowed)', '(\+\s*49|(^|[^0-9])0[1-9])([ /-]?[0-9]){5,}'),
            new FreeTextPattern('phone_keyword', $personal, 'Phone keyword (Tel., Telefon, Handy, Mobil, Rückruf, Rufnummer)', '\m(tel|telefon|handy|mobil|r(ü|Ü)ckruf|rufnummer)\M'),
            new FreeTextPattern('street_address', $personal, 'Street with house number (…straße 12, …str. 3, …weg 5a)', '(stra(ß|ss)e|str\.|weg|gasse|platz|allee|ring|damm)\s*[0-9]{1,4}[a-z]?\M'),
            new FreeTextPattern('postal_code', $personal, 'Postal code followed by a word (five digits, then letters)', '(^|[^0-9])[0-9]{5}\s+([a-z]|ä|ö|ü|Ä|Ö|Ü)'),
            new FreeTextPattern('name_indicator', $personal, 'Salutation or name keyword (Herr, Frau, Hr., Fr., Name, Vorname, Nachname)', '\m(herr|frau|hr|fr|name|vorname|nachname)\M'),
            new FreeTextPattern('email_address', $personal, 'E-mail address', '[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}'),
        ];
    }
}
