<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Application;

use App\Content\Application\Contract\PublishedPageStatisticsInterface;
use App\Content\Application\Message\RefreshPageStatisticsMessage;
use App\Content\Application\MessageHandler\RefreshPageStatisticsMessageHandler;
use App\Content\Domain\Entity\PageTranslation;
use App\Content\Infrastructure\Factory\PageFactory;
use App\Shared\Application\JobRun\CurrentJobRunInterface;
use App\Statistics\AnalysisExplorer\Application\PublicAnalysis\PublicAnalysisProvider;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use App\Tests\Statistics\Support\SavesPublicExplorerViewsTrait;
use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class RefreshPageStatisticsMessageHandlerTest extends KernelTestCase
{
    use InsertsProjectionRowsTrait;
    use SavesPublicExplorerViewsTrait;

    /** @var array<string, int|bool|string|null> */
    private array $metrics = [];

    public function testReplacesTheResultsOfPublishedPagesInBothLanguages(): void
    {
        $this->insertCases();
        $viewId = $this->savePublicView();
        $this->createPage('first', [$this->block($viewId)]);
        $this->createPage('second', [$this->block($viewId)]);
        $this->createPage('draft', [$this->block($this->savePublicView(title: 'On a draft'))], PageTranslation::STATUS_DRAFT);
        $this->createPage('disabled', [['enabled' => false] + $this->block($this->savePublicView(title: 'Switched off'))]);
        self::assertSame(30, $this->shownCases($viewId));

        $this->insertCases();
        self::assertSame(30, $this->shownCases($viewId));
        $this->refresh();

        self::assertSame(60, $this->shownCases($viewId));
        self::assertSame(60, $this->shownCases($viewId, 'de'));
        self::assertSame(['views' => 1, 'results_shown' => 2, 'results_hidden' => 0, 'failures' => 0], $this->metrics);
    }

    public function testClearsTheHomepageSoThatItShowsTheNewNumbers(): void
    {
        $cache = $this->homepageCache();
        $cache->save($cache->getItem('marker')->set(true));

        $this->refresh();

        self::assertFalse($cache->hasItem('marker'));
    }

    public function testAFailedComputationFailsTheRun(): void
    {
        $this->createPage('page', [$this->block($this->savePublicView())]);
        self::getContainer()->get(Connection::class)->executeStatement('ALTER TABLE allocation_stats_projection RENAME TO projection_gone');

        try {
            $this->refresh();
            self::fail('The run has to fail.');
        } catch (\RuntimeException $exception) {
            self::assertSame('2 of 2 page statistics could not be computed.', $exception->getMessage());
        }

        self::assertSame(2, $this->metrics['failures']);
    }

    /** Ten cases of each of three hospitals. */
    private function insertCases(): void
    {
        for ($i = 0; $i < 30; ++$i) {
            $this->insertProjectionRow('2024-03-10 08:00:00', ['hospital_id' => 1 + $i % 3]);
        }
    }

    /**
     * @return array{type: string, data: array<string, mixed>}
     */
    private function block(int $viewId): array
    {
        return ['type' => 'statistic', 'data' => ['title' => 'Our numbers', 'viewId' => $viewId]];
    }

    /**
     * @param list<array<string, mixed>> $content
     */
    private function createPage(string $slug, array $content, string $status = PageTranslation::STATUS_PUBLISHED): void
    {
        PageFactory::createOne(['slug' => $slug, 'status' => $status, 'content' => $content]);
    }

    private function shownCases(int $viewId, string $locale = 'en'): int
    {
        return (int) self::getContainer()->get(PublicAnalysisProvider::class)->get($viewId, $locale)->chartSpecs['bar']['values'][0];
    }

    private function homepageCache(): CacheItemPoolInterface
    {
        $cache = self::getContainer()->get('cache.content.homepage');
        self::assertInstanceOf(CacheItemPoolInterface::class, $cache);

        return $cache;
    }

    private function refresh(): void
    {
        $jobRun = $this->createStub(CurrentJobRunInterface::class);
        $jobRun->method('addMetrics')->willReturnCallback(function (array $metrics): void {
            $this->metrics = $metrics;
        });

        new RefreshPageStatisticsMessageHandler(
            self::getContainer()->get(PublishedPageStatisticsInterface::class),
            self::getContainer()->get(PublicAnalysisProvider::class),
            $this->homepageCache(),
            $jobRun,
            ['en', 'de'],
        )(new RefreshPageStatisticsMessage());
    }
}
