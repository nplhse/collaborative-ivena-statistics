<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Page;

use App\Content\Application\Media\MediaPublicUrlResolver;
use App\Content\Application\Page\PageContentMediaResolver;
use App\Content\Infrastructure\Factory\MediaFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class PageContentMediaResolverTest extends KernelTestCase
{
    public function testImageBlockResolvesMediaIdToSrcAndAlt(): void
    {
        self::bootKernel();

        $media = MediaFactory::createOne([
            'altText' => 'From media',
            'width' => 640,
            'height' => 480,
        ]);

        $sut = self::getContainer()->get(PageContentMediaResolver::class);

        $resolved = $sut->resolve([
            [
                'type' => 'image',
                'data' => [
                    'mediaId' => $media->getId(),
                    'alt' => '',
                ],
            ],
        ]);

        self::assertMatchesRegularExpression('#^/media/\d{4}/\d{2}/[0-9a-f-]{36}\.png$#', $resolved[0]['data']['src']);
        self::assertSame(new MediaPublicUrlResolver()->resolve($media), $resolved[0]['data']['src']);
        self::assertSame('From media', $resolved[0]['data']['alt']);
        self::assertSame(640, $resolved[0]['data']['width']);
        self::assertSame(480, $resolved[0]['data']['height']);
    }

    public function testCtaMediaBlockResolvesPdfUrlAndOpensInNewTab(): void
    {
        self::bootKernel();

        $media = MediaFactory::new()->asPdf()->create();

        $sut = self::getContainer()->get(PageContentMediaResolver::class);

        $resolved = $sut->resolve([
            [
                'type' => 'cta',
                'data' => [
                    'headline' => 'Download',
                    'buttonLabel' => 'PDF',
                    'linkType' => 'media',
                    'mediaId' => $media->getId(),
                ],
            ],
        ]);

        self::assertMatchesRegularExpression('#^/media/\d{4}/\d{2}/[0-9a-f-]{36}\.pdf$#', $resolved[0]['data']['buttonUrl']);
        self::assertTrue($resolved[0]['data']['openInNewTab']);
    }

    public function testLegacyImageWithSrcOnlyIsUnchanged(): void
    {
        self::bootKernel();

        $sut = self::getContainer()->get(PageContentMediaResolver::class);

        $resolved = $sut->resolve([
            [
                'type' => 'image',
                'data' => ['src' => '/legacy.jpg', 'alt' => 'Legacy'],
            ],
        ]);

        self::assertSame('/legacy.jpg', $resolved[0]['data']['src']);
    }

    public function testEveryImageOfAFeaturesBlockIsResolved(): void
    {
        self::bootKernel();

        $first = MediaFactory::createOne(['altText' => 'From media', 'width' => 1000, 'height' => 800]);
        $second = MediaFactory::createOne();

        $resolved = self::getContainer()->get(PageContentMediaResolver::class)->resolve([
            ['type' => 'features', 'data' => ['media' => [
                ['mediaId' => $first, 'caption' => 'Overview'],
                ['mediaId' => (string) $second->getId(), 'alt' => 'Own text'],
            ]]],
        ]);

        $images = $resolved[0]['data']['media'];
        self::assertSame([$first->getId(), new MediaPublicUrlResolver()->resolve($first), 'From media', 1000, 800], [$images[0]['mediaId'], $images[0]['src'], $images[0]['alt'], $images[0]['width'], $images[0]['height']]);
        self::assertSame([new MediaPublicUrlResolver()->resolve($second), 'Own text'], [$images[1]['src'], $images[1]['alt']]);
    }
}
