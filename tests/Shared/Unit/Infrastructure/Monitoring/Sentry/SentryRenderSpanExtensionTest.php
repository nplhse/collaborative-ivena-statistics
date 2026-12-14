<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Monitoring\Sentry;

use App\Shared\Infrastructure\Monitoring\Sentry\SentryRenderSpanExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sentry\ClientBuilder;
use Sentry\State\Hub;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanStatus;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionContext;
use Twig\Profiler\Profile;

final class SentryRenderSpanExtensionTest extends TestCase
{
    private Hub $hub;

    private Transaction $transaction;

    private SentryRenderSpanExtension $extension;

    #[\Override]
    protected function setUp(): void
    {
        $this->hub = new Hub(ClientBuilder::create()->getClient());
        $this->transaction = new Transaction(TransactionContext::make(), $this->hub);
        $this->transaction->initSpanRecorder();
        $this->hub->setSpan($this->transaction);
        $this->extension = new SentryRenderSpanExtension($this->hub);
    }

    #[DataProvider('nestedProfiles')]
    public function testNestedTemplatesAndBlocksOpenNoSpan(Profile $nested): void
    {
        $this->extension->enter(new Profile('@Statistics/dashboard/index.html.twig', Profile::TEMPLATE, '@Statistics/dashboard/index.html.twig'));
        $render = $this->hub->getSpan();

        $this->extension->enter($nested);

        self::assertSame($render, $this->hub->getSpan());
    }

    /**
     * @return iterable<string, array{Profile}>
     */
    public static function nestedProfiles(): iterable
    {
        yield 'block' => [new Profile('@Statistics/dashboard/index.html.twig', Profile::BLOCK, 'body')];
        yield 'partial template' => [new Profile('@Statistics/dashboard/_kpi.html.twig', Profile::TEMPLATE, '@Statistics/dashboard/_kpi.html.twig')];
    }

    public function testOneSpanForTheOutermostTemplateOnly(): void
    {
        $page = new Profile('@Statistics/dashboard/index.html.twig', Profile::TEMPLATE, '@Statistics/dashboard/index.html.twig');
        $block = new Profile('@Statistics/dashboard/index.html.twig', Profile::BLOCK, 'body');
        $partial = new Profile('@Statistics/dashboard/_kpi.html.twig', Profile::TEMPLATE, '@Statistics/dashboard/_kpi.html.twig');
        $this->extension->enter($page);
        $this->extension->enter($block);
        $this->extension->enter($partial);
        $this->extension->leave($partial);
        $this->extension->leave($block);

        $this->extension->leave($page);

        self::assertSame($this->transaction, $this->hub->getSpan());
        $renders = $this->renderSpans();
        self::assertCount(1, $renders);
        self::assertSame('@Statistics/dashboard/index.html.twig', $renders[0]->getDescription());
        self::assertNotNull($renders[0]->getEndTimestamp());
    }

    public function testEachTopLevelRenderGetsItsOwnSpan(): void
    {
        $this->render($this->extension, new Profile('frame_a.html.twig', Profile::TEMPLATE, 'frame_a.html.twig'));

        $this->render($this->extension, new Profile('frame_b.html.twig', Profile::TEMPLATE, 'frame_b.html.twig'));

        self::assertCount(2, $this->renderSpans());
    }

    public function testResetEndsARenderLeftByAnException(): void
    {
        $this->extension->enter(new Profile('page.html.twig', Profile::TEMPLATE, 'page.html.twig'));
        $this->extension->enter(new Profile('page.html.twig', Profile::BLOCK, 'body'));

        $this->extension->reset();

        self::assertSame($this->transaction, $this->hub->getSpan());
        self::assertEquals(SpanStatus::internalError(), $this->renderSpans()[0]->getStatus());
    }

    public function testTheErrorPageIsTracedAgainAfterAReset(): void
    {
        $this->extension->enter(new Profile('page.html.twig', Profile::TEMPLATE, 'page.html.twig'));
        $this->extension->enter(new Profile('page.html.twig', Profile::BLOCK, 'body'));
        $this->extension->reset();

        $this->render($this->extension, new Profile('error.html.twig', Profile::TEMPLATE, 'error.html.twig'));

        self::assertCount(2, $this->renderSpans());
    }

    public function testNoSpanWithoutATransaction(): void
    {
        $hub = new Hub(ClientBuilder::create()->getClient());
        $extension = new SentryRenderSpanExtension($hub);

        $this->render($extension, new Profile('page.html.twig', Profile::TEMPLATE, 'page.html.twig'));

        self::assertNull($hub->getSpan());
    }

    private function render(SentryRenderSpanExtension $extension, Profile $profile): void
    {
        $extension->enter($profile);
        $extension->leave($profile);
    }

    /**
     * @return list<Span>
     */
    private function renderSpans(): array
    {
        return array_values(array_filter(
            $this->transaction->getSpanRecorder()?->getSpans() ?? [],
            static fn (Span $span): bool => 'view.render' === $span->getOp(),
        ));
    }
}
