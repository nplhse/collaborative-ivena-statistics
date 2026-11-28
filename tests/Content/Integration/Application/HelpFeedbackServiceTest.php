<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Application;

use App\Content\Application\Contract\HelpFeedbackStatsQueryInterface;
use App\Content\Application\Event\HelpArticleCommented;
use App\Content\Application\Help\HelpFeedbackService;
use App\Content\Infrastructure\Factory\PageFactory;
use App\Feedback\Domain\Entity\Feedback;
use App\Tests\Support\Content\HelpPages;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class HelpFeedbackServiceTest extends DatabaseKernelTestCase
{
    public function testCommentsOnOtherPagesAreIgnored(): void
    {
        $page = PageFactory::createOne(['title' => 'About', 'slug' => 'about', 'path' => '/about']);
        $user = UserFactory::createOne();
        $service = self::getContainer()->get(HelpFeedbackService::class);

        $service->comment($user, $page, 'About', 'http://localhost/about', 'en', 'Something is missing here.');

        self::assertSame([], $this->feedback());
    }

    public function testOnlyHelpArticlesCanBeAnswered(): void
    {
        $page = PageFactory::createOne(['title' => 'About', 'slug' => 'about', 'path' => '/about']);
        $user = UserFactory::createOne();
        $service = self::getContainer()->get(HelpFeedbackService::class);

        $this->expectException(\InvalidArgumentException::class);

        $service->answer($user, $page, true, 'en');
    }

    public function testCountsAnswersByPage(): void
    {
        $article = HelpPages::article(HelpPages::root(), 'Export', '/help/export', '<p>Text</p>');
        $service = self::getContainer()->get(HelpFeedbackService::class);
        $service->answer(UserFactory::createOne(), $article, true, 'en');
        $service->answer(UserFactory::createOne(), $article, false, 'de');
        $stats = self::getContainer()->get(HelpFeedbackStatsQueryInterface::class);

        $counts = $stats->countsByPage();

        self::assertSame([(int) $article->getId() => ['helpful' => 1, 'unhelpful' => 1]], $counts);
    }

    public function testCountsAreKeptForTheRequest(): void
    {
        $article = HelpPages::article(HelpPages::root(), 'Export', '/help/export', '<p>Text</p>');
        $service = self::getContainer()->get(HelpFeedbackService::class);
        $service->answer(UserFactory::createOne(), $article, true, 'en');
        $stats = self::getContainer()->get(HelpFeedbackStatsQueryInterface::class);
        $stats->countsByPage();
        $service->answer(UserFactory::createOne(), $article, false, 'de');

        $counts = $stats->countsByPage();

        self::assertSame([(int) $article->getId() => ['helpful' => 1, 'unhelpful' => 0]], $counts, 'one query per request');
    }

    public function testCommentsOfUnknownUsersAreDropped(): void
    {
        $article = HelpPages::article(HelpPages::root(), 'Export', '/help/export', '<p>Text</p>');
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);

        $dispatcher->dispatch(new HelpArticleCommented((int) $article->getId(), 999999, 'Export', 'http://localhost/help/export', 'en', 'A valid comment.'));

        self::assertSame([], $this->feedback());
    }

    public function testRejectedCommentsAreDropped(): void
    {
        $article = HelpPages::article(HelpPages::root(), 'Export', '/help/export', '<p>Text</p>');
        $user = UserFactory::createOne();
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);

        $dispatcher->dispatch(new HelpArticleCommented((int) $article->getId(), (int) $user->getId(), 'Export', 'http://localhost/help/export', 'en', str_repeat('x', 5000)));

        self::assertSame([], $this->feedback());
    }

    /**
     * @return list<Feedback>
     */
    private function feedback(): array
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getRepository(Feedback::class)->findAll();
    }
}
