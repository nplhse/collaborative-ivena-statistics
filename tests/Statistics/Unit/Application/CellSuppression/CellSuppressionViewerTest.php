<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\CellSuppression;

use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CellSuppressionViewerTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?list<int>}>
     */
    public static function viewers(): iterable
    {
        yield 'administrators are exempt' => ['admin', null];
        yield 'participants are restricted with their own hospitals' => ['participant', [4, 7]];
        yield 'anonymous viewers own no hospital' => ['anonymous', []];
    }

    /**
     * @param ?list<int> $expected
     */
    #[DataProvider('viewers')]
    public function testOwnHospitalIdsDependOnTheViewer(string $viewerKind, ?array $expected): void
    {
        $admin = new User();
        $users = ['admin' => $admin, 'participant' => new User(), 'anonymous' => null];
        $access = $this->createStub(HospitalAccessInterface::class);
        $access->method('isAdminHospitalScopeUser')->willReturnCallback(static fn (User $user): bool => $user === $admin);
        $access->method('accessibleHospitalIds')->willReturn([4, 7]);
        $viewer = new CellSuppressionViewer($access);

        $ownHospitalIds = $viewer->ownHospitalIds($users[$viewerKind]);

        self::assertSame($expected, $ownHospitalIds);
    }
}
