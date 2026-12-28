<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\AnalysisExplorer\Application\PublicAnalysis;

use App\Statistics\AnalysisExplorer\Application\PublicAnalysis\PublicAnalysisViewChoice;
use App\Statistics\AnalysisExplorer\Application\PublicAnalysis\PublicAnalysisViewChoices;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisViewVisibility;
use App\Tests\Statistics\Support\SavesPublicExplorerViewsTrait;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class PublicAnalysisViewChoicesTest extends KernelTestCase
{
    use SavesPublicExplorerViewsTrait;

    public function testOffersThePublicViewsOfAllUsersWithOwnOnesFirst(): void
    {
        $editor = UserFactory::createOne(['username' => 'editor']);
        $other = UserFactory::createOne(['username' => 'other']);
        $this->savePublicView(title: 'A by other', creator: $other);
        $this->savePublicView(title: 'B by a deleted account');
        $this->savePublicView(title: 'C own', creator: $editor);
        $this->savePublicView(title: 'Private', creator: $editor, visibility: AnalysisViewVisibility::Private);
        $this->savePublicView(title: 'System view', isSystem: true);
        $this->savePublicView(['scope' => ['group' => 'my_hospitals', 'detail' => null]], title: 'Own hospitals', creator: $editor);

        $choices = self::getContainer()->get(PublicAnalysisViewChoices::class)->forEditor($editor);

        self::assertSame(
            [['C own', 'editor', true], ['A by other', 'other', false], ['B by a deleted account', null, false]],
            array_map(static fn (PublicAnalysisViewChoice $choice): array => [$choice->title, $choice->author, $choice->isOwn], $choices),
        );
    }
}
