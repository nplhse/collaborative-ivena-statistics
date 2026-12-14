<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Support;

use App\Statistics\AnalysisExplorer\Application\ExplorerSystemViewSeeder;
use App\User\Domain\Factory\UserFactory;

trait SeedsExplorerSystemViewsTrait
{
    /**
     * Seeds the named system views, or all of them without a slug. Seed only what the test uses: each view costs a
     * config build and an insert. The admin user that owns the views is created once.
     */
    protected function seedExplorerSystemViews(string ...$slugs): void
    {
        if (null === UserFactory::repository()->findOneBy(['username' => 'admin'])) {
            UserFactory::createOne([
                'username' => 'admin',
                'roles' => ['ROLE_USER', 'ROLE_ADMIN'],
            ]);
        }

        static::getContainer()->get(ExplorerSystemViewSeeder::class)->sync([] === $slugs ? null : array_values($slugs));
    }
}
