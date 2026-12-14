<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\UI\DataPrep;

use App\Encounter\UI\DataPrep\DataPrepChangelog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\XliffFileLoader;
use Symfony\Component\Translation\MessageCatalogue;
use Symfony\Component\Yaml\Yaml;

/**
 * The changelog of the data preparation tool (#1130) has an entry for the configured version, newest
 * first, and every note is translated in English and German.
 */
final class DataPrepChangelogTest extends TestCase
{
    private const string ROOT = __DIR__.'/../../../../..';

    /** @var array<string, MessageCatalogue> */
    private static array $catalogues = [];

    public function testNewestEntryIsTheConfiguredVersion(): void
    {
        /** @var array{app: array{encounter: array{data_prep: array{version: string, released_at: string}}}} $config */
        $config = Yaml::parseFile(self::ROOT.'/config/packages/app.yaml');
        $release = $config['app']['encounter']['data_prep'];

        $entries = new DataPrepChangelog()->entries();

        self::assertSame($release['version'], $entries[0]['version'], 'Add a changelog entry when raising app.encounter.data_prep.version.');
        self::assertSame($release['released_at'], $entries[0]['released_at']);
    }

    #[DataProvider('consecutiveEntries')]
    public function testANewerEntryHasAHigherVersion(string $newerVersion, string $newerDate, string $olderVersion, string $olderDate): void
    {
        $higher = version_compare($newerVersion, $olderVersion, '>');

        self::assertTrue($higher, $olderVersion);
    }

    #[DataProvider('consecutiveEntries')]
    public function testANewerEntryIsNotReleasedBeforeTheOlderOne(string $newerVersion, string $newerDate, string $olderVersion, string $olderDate): void
    {
        self::assertGreaterThanOrEqual($olderDate, $newerDate);
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function consecutiveEntries(): iterable
    {
        $entries = new DataPrepChangelog()->entries();
        for ($i = 1, $count = \count($entries); $i < $count; ++$i) {
            yield $entries[$i - 1]['version'].' after '.$entries[$i]['version'] => [$entries[$i - 1]['version'], $entries[$i - 1]['released_at'], $entries[$i]['version'], $entries[$i]['released_at']];
        }
    }

    /**
     * @param list<string> $notes
     */
    #[DataProvider('entries')]
    public function testEveryEntryHasNotes(string $version, array $notes): void
    {
        self::assertNotEmpty($notes, $version);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function entries(): iterable
    {
        foreach (new DataPrepChangelog()->entries() as $entry) {
            yield $entry['version'] => [$entry['version'], $entry['notes']];
        }
    }

    #[DataProvider('notesPerLocale')]
    public function testNotesAreTranslatedInEnglishAndGerman(string $locale, string $note): void
    {
        $catalogue = $this->catalogue($locale);

        $translated = $catalogue->has($note, 'encounter');

        self::assertTrue($translated, sprintf('%s missing in %s', $note, $locale));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function notesPerLocale(): iterable
    {
        foreach (['en', 'de'] as $locale) {
            foreach (new DataPrepChangelog()->entries() as $entry) {
                foreach ($entry['notes'] as $note) {
                    yield $locale.' '.$note => [$locale, $note];
                }
            }
        }
    }

    /**
     * The encounter translations of a locale, loaded once per test run.
     */
    private function catalogue(string $locale): MessageCatalogue
    {
        return self::$catalogues[$locale] ??= new XliffFileLoader()->load(self::ROOT.sprintf('/translations/encounter+intl-icu.%s.xlf', $locale), $locale, 'encounter');
    }
}
