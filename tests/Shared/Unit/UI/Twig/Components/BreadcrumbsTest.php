<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\UI\Twig\Components;

use App\Shared\UI\Twig\Components\Breadcrumbs;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * #1141: a label is translated only when it is a translatable object; a string is printed as it is.
 */
final class BreadcrumbsTest extends TestCase
{
    public function testTheFirstItemLinksToTheHomePage(): void
    {
        $items = $this->component()->getFullItems();

        self::assertSame('[shared] link.home', $items[0]['label']);
        self::assertSame('/route/app_default', $items[0]['path'] ?? null);
        self::assertSame('tabler:home', $items[0]['icon'] ?? null);
    }

    public function testATranslatableLabelIsTranslatedWithItsOwnDomainAndParameters(): void
    {
        $component = $this->component();
        $component->items = [
            ['label' => new TranslatableMessage('blog.list.tag', ['tag' => 'IVENA'], 'content'), 'path' => '/blog'],
        ];

        $items = $component->getFullItems();

        self::assertCount(2, $items);
        self::assertSame('[content] blog.list.tag {tag=IVENA}', $items[1]['label']);
        self::assertSame('/blog', $items[1]['path'] ?? null);
    }

    /**
     * Strings that look like keys are names or text too: the component never translates them.
     *
     * @return iterable<string, array{string}>
     */
    public static function plainStrings(): iterable
    {
        yield 'hospital name' => ['Kiel Klinikum'];
        yield 'looks like a key with a known prefix' => ['title.state.list'];
        yield 'text with a dot' => ['St. Vincentius'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('plainStrings')]
    public function testAPlainStringIsNeverTranslated(string $label): void
    {
        $component = $this->component();
        $component->items = [['label' => $label]];

        self::assertSame($label, $component->getFullItems()[1]['label']);
    }

    private function component(): Breadcrumbs
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(static fn (string $name): string => '/route/'.$name);

        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static function (string $id, array $parameters = [], ?string $domain = null): string {
                $suffix = [] === $parameters ? '' : ' {'.implode(', ', array_map(
                    static fn (string $key, mixed $value): string => $key.'='.(\is_scalar($value) ? (string) $value : ''),
                    array_keys($parameters),
                    $parameters,
                )).'}';

                return '['.$domain.'] '.$id.$suffix;
            },
        );

        return new Breadcrumbs($urlGenerator, $translator);
    }
}
