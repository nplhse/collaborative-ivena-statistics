<?php

declare(strict_types=1);

namespace App\Tests\Content\Functional\Controller;

use App\Content\Domain\Entity\Page;
use App\Content\Domain\Entity\PageTranslation;
use App\Content\Infrastructure\Factory\PageFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The XML sitemap is delivered to guests. Which pages and posts it lists is covered by XmlSitemapProviderTest.
 */
#[ResetDatabase]
final class XmlSitemapControllerTest extends WebTestCase
{
    use Factories;

    public function testGuestGetsTheXmlSitemap(): void
    {
        $client = self::createClient();
        PageFactory::createOne([
            'slug' => 'xml-public-page',
            'path' => '/xml-public-page',
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
        ]);

        $client->request(Request::METHOD_GET, '/sitemap.xml');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'application/xml; charset=UTF-8');
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('<urlset', $content);
        self::assertStringContainsString('<loc>http://localhost/xml-public-page</loc>', $content);
    }
}
