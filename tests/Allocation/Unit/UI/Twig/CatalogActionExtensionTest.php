<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\UI\Twig;

use App\Allocation\Application\Explore\Catalog\CatalogActionFactory;
use App\Allocation\Application\Explore\Catalog\CatalogDimensionKey;
use App\Allocation\UI\Twig\CatalogActionExtension;
use App\Statistics\Application\TopList\TopListCatalogCrossReference;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The actions themselves are covered by CatalogActionFactoryTest; this test only proves the delegation.
 */
final class CatalogActionExtensionTest extends TestCase
{
    public function testCatalogTopListActionReturnsWhatTheFactoryBuildsForTheDimension(): void
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('/statistics/top-lists/top_diagnoses');
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturn('Open top list');
        $factory = new CatalogActionFactory($urlGenerator, $translator, new TopListCatalogCrossReference());
        $extension = new CatalogActionExtension($factory);

        $action = $extension->catalogTopListAction('indication');

        self::assertEquals($factory->forCatalogList(CatalogDimensionKey::Indication), $action);
    }
}
