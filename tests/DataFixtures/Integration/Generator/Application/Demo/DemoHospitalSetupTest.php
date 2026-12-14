<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Integration\Generator\Application\Demo;

use App\DataFixtures\Generator\Application\Demo\DemoHospitalSetup;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The demo wizard names its participants demo, demo2, demo3 and so on (#791).
 */
#[ResetDatabase]
final class DemoHospitalSetupTest extends KernelTestCase
{
    use Factories;

    /**
     * @param list<string> $usernames
     */
    #[DataProvider('participants')]
    public function testTheNextParticipantIsNumberedAfterTheHighestNumber(array $usernames, string $next): void
    {
        foreach ($usernames as $username) {
            UserFactory::createOne(['username' => $username]);
        }

        self::assertSame($next, self::getContainer()->get(DemoHospitalSetup::class)->nextUsername());
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function participants(): iterable
    {
        yield 'no demo participant yet' => [['foo'], 'demo'];
        yield 'the first one' => [['demo'], 'demo2'];
        yield 'after the highest number' => [['demo', 'demo7', 'demo3'], 'demo8'];
        yield 'other names that start with demo' => [['demonstrator', 'demo-7'], 'demo'];
    }
}
