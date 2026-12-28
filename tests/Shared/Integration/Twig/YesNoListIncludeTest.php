<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Twig;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

final class YesNoListIncludeTest extends KernelTestCase
{
    public function testAMissingValueIsNotShownAsNo(): void
    {
        self::bootKernel();

        $html = self::getContainer()->get(Environment::class)->render('@Shared/_includes/yes_no_list.html.twig', [
            'items' => [
                ['label' => 'Ventilation', 'value' => true],
                ['label' => 'Shock', 'value' => false],
                ['label' => 'Pregnancy', 'value' => null],
            ],
        ]);

        $values = new Crawler($html)->filter('dd')->each(static fn (Crawler $value): string => trim($value->text()));
        self::assertSame(['Yes', 'No', '—Not recorded'], $values);
    }
}
