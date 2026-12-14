<?php

declare(strict_types=1);

namespace App\Tests\Notification\Unit\UI\ViewModel;

use App\Notification\Application\Definition\NotificationRegistry;
use App\Notification\Domain\Enum\NotificationPriority;
use App\Notification\UI\ViewModel\NotificationToastGrouper;
use App\Tests\Notification\Doubles\EchoTranslator;
use App\Tests\Notification\Doubles\NotificationRoutes;
use App\Tests\Support\Notification\Type\BatchDoneTestNotification;
use App\Tests\Support\Notification\Type\BatchFailedTestNotification;
use App\Tests\Support\Notification\Type\DigestTestNotification;
use App\Tests\Support\Notification\Type\ToastTestNotification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * test.batch_done and test.batch_failed share the toast group test.batch (linking to /import, texts in the
 * import domain), test.digest is alone in test.digest without a route, test.toast has no group.
 */
final class NotificationToastGrouperTest extends TestCase
{
    public function testToastsWithoutAGroupStayAsTheyAre(): void
    {
        $toasts = [$this->toast(1, 'test.toast', NotificationPriority::Low), $this->toast(2, 'test.toast', NotificationPriority::High)];

        $grouped = $this->grouper()->group($toasts);

        self::assertSame([
            ['toast' => ['id' => 1], 'priority' => NotificationPriority::Low],
            ['toast' => ['id' => 2], 'priority' => NotificationPriority::High],
        ], $grouped);
    }

    public function testASingleToastOfAGroupStaysAsItIs(): void
    {
        $grouped = $this->grouper()->group([$this->toast(1, 'test.batch_done')]);

        self::assertSame([['toast' => ['id' => 1], 'priority' => NotificationPriority::Normal]], $grouped);
    }

    public function testToastsOfUnknownTypesStayAsTheyAre(): void
    {
        $grouped = $this->grouper()->group([$this->toast(1, 'test.removed'), $this->toast(2, 'test.removed')]);

        self::assertSame([1, 2], $this->ids($grouped));
    }

    public function testTheGroupTakesThePlaceOfItsFirstToast(): void
    {
        $toasts = [$this->toast(1, 'test.toast'), $this->toast(2, 'test.batch_done'), $this->toast(3, 'test.toast'), $this->toast(4, 'test.batch_failed')];

        $grouped = $this->grouper()->group($toasts);

        self::assertSame([1, null, 3], $this->ids($grouped));
    }

    public function testTheGroupedTextsCountEveryTypeOfTheGroup(): void
    {
        $grouped = $this->grouper()->group([$this->toast(1, 'test.batch_done'), $this->toast(2, 'test.batch_done')]);

        self::assertSame([
            'id' => null,
            'title' => 'import:notification.toast_group.test.batch.title {"count":2,"test_batch_done":2,"test_batch_failed":0}',
            'message' => 'import:notification.toast_group.test.batch.message {"count":2,"test_batch_done":2,"test_batch_failed":0}',
            'url' => '/import',
        ], $grouped[0]['toast']);
    }

    public function testAGroupWithoutRouteLinksToTheUnreadEntries(): void
    {
        $grouped = $this->grouper()->group([$this->toast(1, 'test.digest'), $this->toast(2, 'test.digest')]);

        self::assertSame('/notifications?filter=unread', $grouped[0]['toast']['url']);
    }

    /**
     * @param list<NotificationPriority> $priorities
     */
    #[DataProvider('priorities')]
    public function testTheGroupTakesTheHighestPriority(array $priorities, NotificationPriority $expected): void
    {
        $toasts = array_map(fn (NotificationPriority $priority): array => $this->toast(1, 'test.batch_done', $priority), $priorities);

        $grouped = $this->grouper()->group($toasts);

        self::assertSame($expected, $grouped[0]['priority']);
    }

    /**
     * @return iterable<string, array{list<NotificationPriority>, NotificationPriority}>
     */
    public static function priorities(): iterable
    {
        yield 'low and high' => [[NotificationPriority::Low, NotificationPriority::High], NotificationPriority::High];
        yield 'urgent first' => [[NotificationPriority::Urgent, NotificationPriority::Normal], NotificationPriority::Urgent];
        yield 'all low' => [[NotificationPriority::Low, NotificationPriority::Low], NotificationPriority::Low];
    }

    /**
     * @return array{toast: array<string, mixed>, type: string, priority: NotificationPriority}
     */
    private function toast(int $id, string $type, NotificationPriority $priority = NotificationPriority::Normal): array
    {
        return ['toast' => ['id' => $id], 'type' => $type, 'priority' => $priority];
    }

    /**
     * @param list<array{toast: array<string, mixed>, priority: NotificationPriority}> $grouped
     *
     * @return list<mixed>
     */
    private function ids(array $grouped): array
    {
        return array_map(static fn (array $entry): mixed => $entry['toast']['id'], $grouped);
    }

    private function grouper(): NotificationToastGrouper
    {
        return new NotificationToastGrouper(
            new NotificationRegistry([
                'test.toast' => ToastTestNotification::class,
                'test.batch_done' => BatchDoneTestNotification::class,
                'test.batch_failed' => BatchFailedTestNotification::class,
                'test.digest' => DigestTestNotification::class,
            ]),
            new EchoTranslator(),
            NotificationRoutes::urlGenerator(),
        );
    }
}
