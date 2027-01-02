<?php

declare(strict_types=1);

namespace App\Tests\Content\Unit\Application\Page;

use App\Content\Application\Page\PageContentValidator;
use PHPUnit\Framework\Attributes\DataProvider;

final class PageContentValidatorPluginsTest extends PageContentValidatorTestCase
{
    private const array PLUGIN = ['title' => 'ED Visits', 'text' => 'Links visits.', 'linkUrl' => 'https://github.com/nplhse/cois-ed-visit'];

    public function testPackageAndIconAreOptional(): void
    {
        self::assertSame([], $this->validate([
            self::PLUGIN,
            [...self::PLUGIN, 'package' => '', 'icon' => ''],
            [...self::PLUGIN, 'package' => 'nplhse/cois-ed-visit', 'icon' => 'tabler:puzzle'],
        ]));
    }

    public function testNeedsOneToTwelvePlugins(): void
    {
        self::assertSame(['Block 1: page.validation.plugins_required'], $this->validate([]));
        self::assertSame([], $this->validate(array_fill(0, 12, self::PLUGIN)));
        self::assertSame(['Block 1: page.validation.plugins_too_many'], $this->validate(array_fill(0, 13, self::PLUGIN)));
    }

    public function testEveryPluginNeedsNameTextAndRepository(): void
    {
        self::assertSame([
            'Block 1 plugin 1: data.title is required.',
            'Block 1 plugin 1: data.text is required.',
            'Block 1 plugin 1: data.linkUrl is required.',
            'Block 1 plugin 2: must be an object.',
        ], $this->validate([['package' => 'nplhse/cois-ed-visit'], 'not a plugin']));
    }

    #[DataProvider('invalidValues')]
    public function testRejectsInvalidValues(string $field, string $value, string $message): void
    {
        self::assertSame(['Block 1 plugin 1: page.validation.'.$message], $this->validate([[...self::PLUGIN, $field => $value]]));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function invalidValues(): iterable
    {
        yield 'script as repository' => ['linkUrl', 'javascript:alert(1)', 'plugins_invalid_repository'];
        yield 'path on this site as repository' => ['linkUrl', '/plugins', 'plugins_invalid_repository'];
        yield 'package without vendor' => ['package', 'cois-ed-visit', 'plugins_invalid_package'];
        yield 'second command after the package' => ['package', 'nplhse/cois-ed-visit; rm -rf .', 'plugins_invalid_package'];
        yield 'package with version' => ['package', 'nplhse/cois-ed-visit:dev-main', 'plugins_invalid_package'];
        yield 'icon name' => ['icon', 'info circle', 'cards_invalid_icon'];
    }

    /**
     * @param list<mixed> $items
     *
     * @return list<string>
     */
    private function validate(array $items): array
    {
        return new PageContentValidator($this->translator())->validate([['type' => 'plugins', 'data' => ['items' => $items]]]);
    }
}
