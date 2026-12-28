<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Infrastructure\Repository;

use App\Content\Application\Contract\HelpFeedbackLookupInterface;
use App\Content\Domain\Entity\HelpFeedback;
use App\Content\Infrastructure\Repository\HelpFeedbackRepository;
use App\Tests\Support\Content\HelpPages;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(HelpFeedbackRepository::class)]
final class HelpFeedbackRepositoryTest extends DatabaseKernelTestCase
{
    public function testFindsTheAnswerOfThisUserForThisArticle(): void
    {
        $root = HelpPages::root();
        $article = HelpPages::article($root, 'Export', '/help/export', '<p>Text</p>');
        $other = HelpPages::article($root, 'Import', '/help/import', '<p>Text</p>');
        $user = UserFactory::createOne();
        $otherUser = UserFactory::createOne();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $now = new \DateTimeImmutable('2026-12-18 10:00');
        $em->persist(new HelpFeedback($article, $user, true, 'en', $now));
        $em->persist(new HelpFeedback($other, $user, false, 'en', $now));
        $em->persist(new HelpFeedback($article, $otherUser, false, 'de', $now));
        $em->flush();
        $lookup = self::getContainer()->get(HelpFeedbackLookupInterface::class);

        $found = $lookup->findByUserAndPage($user, $article);

        self::assertInstanceOf(HelpFeedback::class, $found);
        self::assertTrue($found->isHelpful());
        self::assertNull($lookup->findByUserAndPage(UserFactory::createOne(), $article));
    }
}
