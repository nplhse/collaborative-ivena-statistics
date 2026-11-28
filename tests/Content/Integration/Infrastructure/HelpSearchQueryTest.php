<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Infrastructure;

use App\Content\Application\Contract\HelpSearchQueryInterface;
use App\Content\Application\Help\HelpSearchHit;
use App\Content\Domain\Entity\Page;
use App\Content\Domain\Entity\PageTranslation;
use App\Tests\Support\Content\HelpPages;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Fixture: "export" is the title of one article and only text of another; one article has a German translation, one
 * only English, one a German draft.
 */
final class HelpSearchQueryTest extends DatabaseKernelTestCase
{
    private Page $root;
    private Page $export;
    private Page $rejects;
    private Page $limits;
    private Page $explorer;

    #[\Override]
    protected function setUp(): void
    {
        $root = $this->root = HelpPages::root();
        $this->export = HelpPages::article($root, 'Preparing the IVENA export', '/help/export', '<p>Choose one quarter at a time.</p>', 0, ['summary' => 'Create the CSV file in IVENA, not in a spreadsheet.']);
        $this->rejects = HelpPages::article($root, 'Understanding rejected rows', '/help/rejected-rows', '<p>Rows that fail the plausibility checks are rejected.</p>');
        HelpPages::german($this->rejects, 'Abgelehnte Zeilen verstehen', '/hilfe/abgelehnte-zeilen', '<p>Zeilen, die die Plausibilitätsprüfung nicht bestehen, werden abgelehnt.</p>');
        $this->limits = HelpPages::article($root, 'File size limits', '/help/limits', '<p>Large files take longer; split the export by quarter.</p>');
        $this->explorer = HelpPages::article($root, 'Analysis explorer', '/help/explorer', '<p>Filter the allocations.</p>');
        HelpPages::german($this->explorer, 'Analyse-Explorer', '/hilfe/explorer', '<p>Geheimer Entwurf.</p>', PageTranslation::STATUS_DRAFT);
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function searches(): iterable
    {
        yield 'title matches rank above text matches' => ['export', 'en', ['Preparing the IVENA export', 'File size limits']];
        yield 'a word matches as prefix' => ['rej', 'en', ['Understanding rejected rows']];
        yield 'every word matches as prefix' => ['rejected plausib', 'en', ['Understanding rejected rows']];
        yield 'all words are required' => ['rejected quarter', 'en', []];
        yield 'English words are stemmed' => ['rejecting', 'en', ['Understanding rejected rows']];
        yield 'abgelehnten and abgelehnt share the German stem' => ['abgelehnten', 'de', ['Abgelehnte Zeilen verstehen']];
        yield 'the German version is shown, so its English text is not searched' => ['rejected', 'de', []];
        yield 'articles without German version fall back to English' => ['export', 'de', ['Preparing the IVENA export', 'File size limits']];
        yield 'a German draft is not shown' => ['filter', 'de', ['Analysis explorer']];
        yield 'the text of a German draft is not searched' => ['geheimer', 'de', []];
        yield 'query syntax alone finds nothing' => ['& | ! :* ()', 'en', []];
        yield 'query syntax around a word is ignored' => ["rows' & !", 'en', ['Understanding rejected rows']];
    }

    /**
     * @param list<string> $expectedTitles
     */
    #[DataProvider('searches')]
    public function testSearchFindsTheMatchingArticles(string $terms, string $locale, array $expectedTitles): void
    {
        $hits = $this->search($terms, $locale);

        self::assertSame($expectedTitles, $this->titles($hits));
    }

    public function testOnlyTheGivenArticlesAreSearched(): void
    {
        $query = self::getContainer()->get(HelpSearchQueryInterface::class);

        $hits = $query->search('export', [(int) $this->limits->getId()], 'en', 'en');

        self::assertSame(['File size limits'], $this->titles($hits));
    }

    public function testNoArticlesGiveNoHits(): void
    {
        $query = self::getContainer()->get(HelpSearchQueryInterface::class);

        $hits = $query->search('export', [], 'en', 'en');

        self::assertSame([], $hits);
    }

    public function testAHitHasThePathAndTheExcerptMarksMatches(): void
    {
        $hits = $this->search("rows' & !", 'en');

        self::assertSame('/help/rejected-rows', $hits[0]->path);
        self::assertStringContainsString('<mark>Rows</mark>', $hits[0]->passages()[0]['html']);
    }

    public function testDistantMatchesBecomeSeparatePassages(): void
    {
        $filler = implode(' ', array_fill(0, 60, 'unrelated words in between'));
        $long = HelpPages::article($this->root, 'Long article', '/help/long', '<p>Checklist first. '.$filler.' At the end the checklist again.</p>');
        $query = self::getContainer()->get(HelpSearchQueryInterface::class);

        $hits = $query->search('checklist', [(int) $long->getId()], 'en', 'en');

        $passages = $hits[0]->passages();
        self::assertCount(2, $passages, 'one passage per place in the text');
        self::assertStringStartsWith('<mark>Checklist</mark>', $passages[0]['html']);
        self::assertStringContainsString('<mark>checklist</mark>', $passages[1]['html']);
        self::assertSame([false, true], [$passages[0]['cutBefore'], $passages[0]['cutAfter']], 'the first passage starts at the beginning');
        self::assertSame([true, false], [$passages[1]['cutBefore'], $passages[1]['cutAfter']], 'the second ends with the text, without its full stop');
    }

    public function testAShortTextIsShownWhole(): void
    {
        $hits = $this->search('plausibility', 'en');

        $passage = $hits[0]->passages()[0];
        self::assertSame([false, false], [$passage['cutBefore'], $passage['cutAfter']]);
    }

    public function testTheSummaryIsSearchedAndReturned(): void
    {
        $hits = $this->search('spreadsheet', 'en');

        self::assertSame(['Preparing the IVENA export'], $this->titles($hits), 'the word only occurs in the summary');
        self::assertSame('Create the CSV file in IVENA, not in a spreadsheet.', $hits[0]->summary);
    }

    public function testAnArticleWithoutSummaryReturnsNone(): void
    {
        $hits = $this->search('plausibility', 'en');

        self::assertNull($hits[0]->summary);
    }

    /**
     * @return list<HelpSearchHit>
     */
    private function search(string $terms, string $locale): array
    {
        $ids = array_map(static fn (Page $page): int => (int) $page->getId(), [$this->export, $this->rejects, $this->limits, $this->explorer]);

        return self::getContainer()->get(HelpSearchQueryInterface::class)->search($terms, $ids, $locale, 'en');
    }

    /**
     * @param list<HelpSearchHit> $hits
     *
     * @return list<string>
     */
    private function titles(array $hits): array
    {
        return array_map(static fn (HelpSearchHit $hit): string => $hit->title, $hits);
    }
}
