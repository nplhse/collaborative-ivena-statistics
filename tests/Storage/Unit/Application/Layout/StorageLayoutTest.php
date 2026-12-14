<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Application\Layout;

use App\Storage\Application\Layout\ReleaseDirectory;
use App\Storage\Application\Layout\SharedLink;
use App\Storage\Application\Layout\StorageLayout;
use App\Storage\Domain\Enum\MeasurementMode;
use PHPUnit\Framework\TestCase;

final class StorageLayoutTest extends TestCase
{
    public function testDeployerLayoutListsSharedPathsOnBothSides(): void
    {
        $layout = StorageLayout::deployer(
            '/deploy',
            new ReleaseDirectory('11', '/deploy/releases/11'),
            [new ReleaseDirectory('10', '/deploy/releases/10')],
            '/deploy/shared',
            [new SharedLink('public/media', 'uploads/media')],
        );

        self::assertSame(MeasurementMode::Deployer, $layout->mode);
        self::assertSame(['public/media'], $layout->sharedReleasePaths());
        self::assertSame(['uploads/media'], $layout->linkedSharedPaths());
    }
}
