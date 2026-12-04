<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application;

use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\StatisticsHospitalScopeLabelResolver;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class StatisticsHospitalScopeLabelResolverTest extends TestCase
{
    /**
     * @return iterable<string, array{bool, bool, string}>
     */
    public static function viewers(): iterable
    {
        yield 'admin' => [true, true, 'Hospitals'];
        yield 'participant' => [true, false, 'My hospitals'];
        yield 'anonymous' => [false, false, 'My hospitals'];
    }

    #[DataProvider('viewers')]
    public function testOnlyAdminsSeeTheHospitalsLabel(bool $signedIn, bool $admin, string $expected): void
    {
        $access = $this->createStub(HospitalAccessInterface::class);
        $access->method('isAdminHospitalScopeUser')->willReturn($admin);

        $label = new StatisticsHospitalScopeLabelResolver($access, $this->translator())->groupLabel($signedIn ? new User() : null);

        self::assertSame($expected, $label);
    }

    public function testTheLocaleIsPassedOn(): void
    {
        $label = new StatisticsHospitalScopeLabelResolver($this->createStub(HospitalAccessInterface::class), $this->translator())
            ->groupLabel(null, 'de');

        self::assertSame('Meine Kliniken', $label);
    }

    private function translator(): TranslatorInterface
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnMap([
            ['stats.filter.scope.hospitals', [], 'statistics', null, 'Hospitals'],
            ['stats.filter.scope.my_hospitals', [], 'statistics', null, 'My hospitals'],
            ['stats.filter.scope.my_hospitals', [], 'statistics', 'de', 'Meine Kliniken'],
        ]);

        return $translator;
    }
}
