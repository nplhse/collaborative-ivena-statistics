<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\UI\Http\Controller;

use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\DTO\StatisticsFilterInput;
use App\Statistics\UI\Http\Controller\StatisticsFilterInputFactory;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class StatisticsFilterInputFactoryTest extends TestCase
{
    /**
     * @return iterable<string, array{bool, bool, bool, string}>
     */
    public static function defaultScopes(): iterable
    {
        yield 'anonymous' => [false, false, false, 'public'];
        yield 'user without hospital access' => [true, false, false, 'public'];
        yield 'participant with own hospital' => [true, false, true, 'my_hospitals'];
        yield 'admin' => [true, true, true, 'public'];
    }

    #[DataProvider('defaultScopes')]
    public function testWithoutQueryOnlyAParticipantWithHospitalsStartsInMyHospitals(
        bool $signedIn,
        bool $admin,
        bool $canUseMyHospitals,
        string $expectedScope,
    ): void {
        $input = $this->fromQuery([], $signedIn ? new User() : null, $admin, $canUseMyHospitals);

        self::assertSame($expectedScope, $input->scope);
        self::assertSame('last_12_months', $input->period);
        self::assertFalse($input->hasScopeQueryParameter);
    }

    public function testAnExplicitScopeWinsOverTheDefault(): void
    {
        $input = $this->fromQuery(['scope' => 'my_hospitals'], new User(), true, true);

        self::assertSame('my_hospitals', $input->scope);
        self::assertTrue($input->hasScopeQueryParameter);
    }

    public function testTheQueryValuesAreTakenOver(): void
    {
        $input = $this->fromQuery([
            'scope' => 'hospital',
            'hospital' => '7',
            'cohort' => 'urban_full',
            'state' => '3',
            'dispatch_area' => '4',
            'period' => 'quarter',
            'year' => '2025',
            'month' => '5',
            'quarter' => '2',
        ], null, false, false);

        self::assertEquals(
            new StatisticsFilterInput('hospital', '7', 'urban_full', '3', '4', 'quarter', '2025', '5', '2', true),
            $input,
        );
    }

    public function testAnEmptyQueryLeavesTheOtherValuesEmpty(): void
    {
        $input = $this->fromQuery(['period' => 'all'], null, false, false);

        self::assertEquals(new StatisticsFilterInput('public', '', '', '', '', 'all', null, null, null, false), $input);
    }

    /**
     * @param array<string, string> $query
     */
    private function fromQuery(array $query, ?User $user, bool $admin, bool $canUseMyHospitals): StatisticsFilterInput
    {
        $access = $this->createStub(HospitalAccessInterface::class);
        $access->method('isAdminHospitalScopeUser')->willReturn($admin);
        $access->method('canUseMyHospitalsScope')->willReturn($canUseMyHospitals);

        return new StatisticsFilterInputFactory($access)->fromQuery(new Request($query)->query, $user);
    }
}
