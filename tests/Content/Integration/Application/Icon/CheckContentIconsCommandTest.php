<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Application\Icon;

use App\Content\Application\Icon\ContentIconUsage;
use App\Content\Infrastructure\Factory\PageFactory;
use App\Content\Infrastructure\Factory\PageTranslationFactory;
use App\Content\Infrastructure\Query\ContentIconUsageQuery;
use App\Content\UI\Console\Command\CheckContentIconsCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * `app:content:check-icons` (#2569) reads page icons, custom highlight icons and card icons and lists the ones that
 * are not installed or not in the content icon list. It changes nothing.
 */
#[CoversClass(CheckContentIconsCommand::class)]
#[CoversClass(ContentIconUsageQuery::class)]
#[CoversClass(ContentIconUsage::class)]
#[ResetDatabase]
final class CheckContentIconsCommandTest extends KernelTestCase
{
    public function testListedAndInstalledIconsPass(): void
    {
        PageFactory::createOne(['icon' => 'tabler:building-hospital']);

        self::bootKernel();
        $result = self::runCommand('app:content:check-icons');

        $this->assertCommandIsSuccessful($result);
        self::assertStringContainsString('All 1 stored icon(s)', $result->getDisplay());
    }

    public function testIconsOutsideTheListAloneDoNotFail(): void
    {
        PageFactory::createOne(['icon' => 'tabler:arrow-left']);

        self::bootKernel();
        $result = self::runCommand('app:content:check-icons');

        $this->assertCommandIsSuccessful($result);
        self::assertStringContainsString('not in the list', $result->getDisplay());
        self::assertStringContainsString('Icons outside the list stay valid', $result->getDisplay());
    }

    public function testIconsOutsideTheListAreReportedAndMissingIconsFail(): void
    {
        $page = PageFactory::new()->withoutDefaultTranslation()->create(['icon' => 'tabler:arrow-left']);
        PageTranslationFactory::createOne([
            'page' => $page,
            'content' => [
                ['type' => 'highlight', 'enabled' => true, 'data' => ['html' => '<p>x</p>', 'iconMode' => 'custom', 'icon' => 'tabler:bulb']],
                ['type' => 'highlight', 'enabled' => true, 'data' => ['html' => '<p>x</p>', 'iconMode' => 'auto', 'icon' => 'tabler:not-installed']],
                ['type' => 'cards', 'enabled' => true, 'data' => ['items' => [
                    ['icon' => 'tabler:news', 'title' => 'A', 'html' => '<p>a</p>'],
                    ['icon' => 'tabler:not-installed', 'title' => 'B', 'html' => '<p>b</p>'],
                ]]],
                ['type' => 'plugins', 'enabled' => true, 'data' => ['items' => [['icon' => 'tabler:not-installed-either', 'title' => 'C']]]],
            ],
        ]);

        self::bootKernel();
        $result = self::runCommand('app:content:check-icons');
        $display = preg_replace('/\s+/', ' ', $result->getDisplay());

        $this->assertCommandFailed($result);
        self::assertStringContainsString(sprintf('Page %d tabler:arrow-left not in the list', (int) $page->getId()), (string) $display);
        self::assertStringContainsString('block 3, card 2 tabler:not-installed not installed', (string) $display);
        self::assertStringContainsString('block 4, plugin 1 tabler:not-installed-either not installed', (string) $display);
        self::assertStringContainsString('2 icon(s) are not installed', (string) $display);
        self::assertStringNotContainsString('tabler:bulb', (string) $display);
        self::assertStringNotContainsString('block 2', (string) $display);
    }
}
