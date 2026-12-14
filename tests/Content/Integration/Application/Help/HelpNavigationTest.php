<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Application\Help;

use App\Content\Application\Help\HelpNavigation;
use App\Tests\Support\Content\HelpPages;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/** The neighbours of a help article in reading order (#596). */
final class HelpNavigationTest extends DatabaseKernelTestCase
{
    public function testAnArticleHasThePreviousAndNextArticleInReadingOrder(): void
    {
        $root = HelpPages::root();
        $first = HelpPages::article($root, 'Import', '/help/import', '<p>Text</p>', 1);
        $second = HelpPages::article($root, 'Export', '/help/export', '<p>Text</p>', 2);
        $third = HelpPages::article($root, 'Statistics', '/help/statistics', '<p>Text</p>', 3);
        self::getContainer()->get(RequestStack::class)->push(Request::create('/'));

        $neighbours = self::getContainer()->get(HelpNavigation::class)->neighbours((int) $second->getId());

        self::assertSame($first->getId(), $neighbours['previous']?->pageId);
        self::assertSame($third->getId(), $neighbours['next']?->pageId);
    }

    public function testAnArticleOutsideTheHelpTreeHasNoNeighbours(): void
    {
        HelpPages::article(HelpPages::root(), 'Export', '/help/export', '<p>Text</p>');
        self::getContainer()->get(RequestStack::class)->push(Request::create('/'));

        $neighbours = self::getContainer()->get(HelpNavigation::class)->neighbours(999999);

        self::assertSame(['previous' => null, 'next' => null], $neighbours);
    }
}
