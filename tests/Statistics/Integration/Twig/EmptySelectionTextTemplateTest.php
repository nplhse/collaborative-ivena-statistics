<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;

final class EmptySelectionTextTemplateTest extends KernelTestCase
{
    protected function tearDown(): void
    {
        if (self::$booted) {
            self::getContainer()->get(LocaleSwitcher::class)->reset();
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function locales(): iterable
    {
        yield 'English' => ['en', 'No cases or no data for this selection.'];
        yield 'German' => ['de', 'Keine Fälle oder keine Daten für diese Auswahl.'];
    }

    /**
     * #2996: an empty table says that the selection is empty.
     */
    #[DataProvider('locales')]
    public function testTableWithoutRowsNamesTheEmptySelection(string $locale, string $expected): void
    {
        self::bootKernel();
        self::getContainer()->get(LocaleSwitcher::class)->setLocale($locale);
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);

        $html = $twig->render('@Statistics/dashboard/_analysis_table_inner.html.twig', ['tablePayload' => ['rows' => []]]);

        self::assertStringContainsString($expected, $html);
    }
}
