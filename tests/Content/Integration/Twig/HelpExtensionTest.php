<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Twig;

use App\Content\Domain\Entity\Page;
use App\Tests\Support\Content\HelpPages;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;

final class HelpExtensionTest extends DatabaseKernelTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        $root = HelpPages::root();
        HelpPages::article($root, 'Rejected rows', '/help/rejected-rows', '<p>Text</p>', 0, ['helpKey' => 'import.rejects']);
        HelpPages::article($root, 'Import status', '/help/import-status', '<p>Text</p>', 1, ['helpKey' => 'import.status']);
        HelpPages::article($root, 'Members', '/help/members', '<p>Text</p>', 2, ['helpKey' => 'members', 'visibility' => Page::VISIBILITY_AUTHENTICATED]);
        self::getContainer()->get(RequestStack::class)->push(Request::create('/'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function helpLinks(): iterable
    {
        yield 'a visible article' => ['import.rejects', '/help/rejected-rows'];
        yield 'an unknown key' => ['import.missing', 'none'];
        yield 'an article hidden from visitors' => ['members', 'none'];
    }

    #[DataProvider('helpLinks')]
    public function testHelpLinkResolvesTheKeyToTheVisibleArticle(string $key, string $expected): void
    {
        $template = "{{ help_link(key) ?? 'none' }}";

        $output = $this->render($template, ['key' => $key]);

        self::assertSame($expected, $output);
    }

    public function testVisitorsSeeThePublicTopics(): void
    {
        $template = "{{ help_topics()|map(t => t.title)|join(',') }}";

        $output = $this->render($template);

        self::assertSame('Rejected rows,Import status', $output);
    }

    public function testHelpLinkComponentRendersAButtonForAVisibleArticle(): void
    {
        $template = "{{ component('Content:HelpLink', {key: 'import.status'}) }}";

        $html = $this->render($template);

        self::assertStringContainsString('href="/help/import-status"', $html);
        self::assertStringContainsString('data-help-key="import.status"', $html);
        self::assertStringContainsString('class="btn btn-icon btn-ghost-primary d-print-none"', $html);
        self::assertStringContainsString('aria-label="Help for this area"', $html);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function keysWithoutButton(): iterable
    {
        yield 'an unknown key' => ['import.missing'];
        yield 'an article hidden from visitors' => ['members'];
    }

    #[DataProvider('keysWithoutButton')]
    public function testHelpLinkComponentRendersNothingWithoutAVisibleArticle(string $key): void
    {
        $template = "{{ component('Content:HelpLink', {key: key}) }}";

        $html = $this->render($template, ['key' => $key]);

        self::assertSame('', trim($html));
    }

    public function testHelpLinkComponentAddsExtraClasses(): void
    {
        $template = "{{ component('Content:HelpLink', {key: 'import.status', class: 'btn-sm'}) }}";

        $html = $this->render($template);

        self::assertStringContainsString('class="btn btn-icon btn-ghost-primary d-print-none btn-sm"', $html);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function render(string $template, array $context = []): string
    {
        $twig = self::getContainer()->get(Environment::class);

        return $twig->createTemplate($template)->render($context);
    }
}
