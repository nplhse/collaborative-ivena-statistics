<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Infrastructure;

use App\Content\Domain\Entity\Page;
use App\Content\Domain\Entity\PageTranslation;
use App\Content\Infrastructure\Factory\PageFactory;
use App\Content\Infrastructure\Factory\PageTranslationFactory;
use App\Statistics\AnalysisExplorer\Application\PublicAnalysis\PublicAnalysisUsage;
use App\Statistics\AnalysisExplorer\Application\PublicAnalysis\PublicAnalysisUsageInterface;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class PageStatisticUsageQueryTest extends KernelTestCase
{
    private const int VIEW_ID = 7;

    public function testNamesOnlyPagesTheUserMayOpenAndCountsTheOthers(): void
    {
        $page = PageFactory::createOne(['title' => 'About us', 'locale' => 'en', 'content' => [$this->block()]]);
        PageTranslationFactory::createOne(['page' => $page, 'title' => 'Über uns', 'locale' => 'de', 'content' => [$this->block()]]);
        PageFactory::createOne(['title' => 'Members', 'visibility' => Page::VISIBILITY_AUTHENTICATED, 'content' => [$this->block()]]);
        PageFactory::createOne(['title' => 'Unpublished', 'status' => PageTranslation::STATUS_DRAFT, 'content' => [$this->block()]]);
        $changed = PageFactory::createOne(['title' => 'Being edited', 'content' => []]);
        $changed->getTranslations()->first()->saveDraft([$this->block()]);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        PageFactory::createOne(['title' => 'Switched off', 'content' => [['enabled' => false] + $this->block()]]);
        PageFactory::createOne(['title' => 'Other view', 'content' => [$this->block(8)]]);

        $usage = $this->usageFor('ROLE_USER', 'de');
        self::assertSame(['Über uns', 'Members'], $usage->pageTitles);
        self::assertSame(2, $usage->otherPages);

        $usage = $this->usageFor('ROLE_ADMIN', 'en');
        self::assertSame(['About us', 'Members', 'Unpublished', 'Being edited'], $usage->pageTitles);
        self::assertSame(0, $usage->otherPages);
    }

    public function testAnUnusedViewHasNoPages(): void
    {
        PageFactory::createOne(['content' => [$this->block(8)]]);

        self::assertFalse($this->usageFor('ROLE_ADMIN', 'en')->isUsed());
    }

    private function usageFor(string $role, string $locale): PublicAnalysisUsage
    {
        $user = UserFactory::createOne(['roles' => [$role]]);
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        return self::getContainer()->get(PublicAnalysisUsageInterface::class)->ofView(self::VIEW_ID, $locale);
    }

    /**
     * @return array{type: string, data: array<string, mixed>}
     */
    private function block(int $viewId = self::VIEW_ID): array
    {
        return ['type' => 'statistic', 'data' => ['title' => 'Our numbers', 'viewId' => $viewId]];
    }
}
