<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Demo;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;

/** The demo banner (ADR 023) tells visitors of the demo environment that every record is synthetic. */
final class DemoBannerTemplateTest extends KernelTestCase
{
    public function testBannerSaysThatAllDataIsSynthetic(): void
    {
        self::bootKernel();
        $twig = self::getContainer()->get(Environment::class);

        $html = $twig->render('@Shared/_includes/demo_banner.html.twig');

        self::assertStringContainsString('id="demo-environment-banner"', $html);
        self::assertStringContainsString('Demo environment.', $html);
        self::assertStringContainsString('All hospitals, users and records shown here are synthetic.', $html);
    }
}
