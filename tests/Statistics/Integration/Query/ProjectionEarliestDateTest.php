<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query;

use App\Statistics\Application\Contract\ProjectionEarliestDateProviderInterface;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ProjectionEarliestDateTest extends KernelTestCase
{
    use InsertsProjectionRowsTrait;

    public function testReturnsTheDateOfTheFirstCase(): void
    {
        self::bootKernel();
        $this->insertProjectionRow('2025-07-01 09:00:00');
        $this->insertProjectionRow('2024-03-10 08:15:00');
        $this->insertProjectionRow('2026-01-20 10:00:00');

        $earliest = self::getContainer()->get(ProjectionEarliestDateProviderInterface::class)->getEarliestCreatedAt();

        self::assertEquals(new \DateTimeImmutable('2024-03-10 08:15:00'), $earliest);
    }
}
