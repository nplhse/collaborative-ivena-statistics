<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * A comparison opened by its address never shows a hospital the user may not evaluate there (#3029). May 2026:
 *
 * - "own", owned by the viewer: 12 cases aged 40
 * - "granted", statistics permission without benchmarking: 20 cases aged 40
 * - "foreign", no access: 100 cases aged 90
 *
 * "My hospitals" is "own" on the benchmarking page (12 cases), and "own" and "granted" on the overview.
 */
#[ResetDatabase]
final class ComparisonHospitalAccessTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use InsertsProjectionRowsTrait;

    private KernelBrowser $client;

    private int $granted;

    private int $foreign;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::mockTime(new \DateTimeImmutable('2026-06-15 10:00:00'));
        $participant = ['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'], 'locale' => 'en'];
        $viewer = UserFactory::createOne($participant);
        $owner = UserFactory::createOne($participant);
        $own = (int) HospitalFactory::createOne(['name' => 'Own', 'owner' => $viewer])->getId();
        $granted = HospitalFactory::createOne(['name' => 'Granted hospital', 'owner' => $owner]);
        HospitalAccessGrantFactory::createOne(['hospital' => $granted, 'user' => $viewer]);
        $this->granted = (int) $granted->getId();
        $this->foreign = (int) HospitalFactory::createOne(['name' => 'Foreign hospital', 'owner' => $owner])->getId();
        foreach ([[$own, 12, 40], [$this->granted, 20, 40], [$this->foreign, 100, 90]] as [$hospitalId, $cases, $age]) {
            for ($i = 0; $i < $cases; ++$i) {
                $this->insertProjectionRow('2026-05-10 10:00:00', ['hospital_id' => $hospitalId, 'age' => $age]);
            }
        }
        $this->client->loginUser($viewer);
    }

    public function testThePrimarySideFallsBackToTheHospitalsTheUserMayBenchmark(): void
    {
        foreach ([$this->granted, $this->foreign] as $hospitalId) {
            $this->client->request(Request::METHOD_GET, '/statistics/benchmarking', [
                'scope' => 'hospital',
                'hospital' => (string) $hospitalId,
                'period' => 'last_12_months',
                'comparison_scope' => 'my_hospitals',
            ]);

            $this->assertSide('primary');
        }
    }

    public function testTheComparisonSideFallsBackToTheHospitalsTheUserMayBenchmark(): void
    {
        foreach ([$this->granted, $this->foreign] as $hospitalId) {
            $this->client->request(Request::METHOD_GET, '/statistics/benchmarking', [
                'scope' => 'my_hospitals',
                'period' => 'last_12_months',
                'comparison_scope' => 'hospital',
                'comparison_hospital' => (string) $hospitalId,
            ]);

            $this->assertSide('comparison');
        }
    }

    public function testTheSelfBenchmarkOfTheOverviewDoesNotReadAForeignHospital(): void
    {
        $this->client->request(Request::METHOD_GET, '/statistics/overview/self-benchmark', [
            'scope' => 'hospital',
            'hospital' => (string) $this->foreign,
            'period' => 'month',
            'year' => '2026',
            'month' => '5',
        ]);

        self::assertResponseIsSuccessful();
        // "Own" and "granted" are aged 40, "foreign" would give 90.
        self::assertSelectorTextContains('[data-testid="stats-executive-kpi-median_age"]', '40.0');
        self::assertStringNotContainsString('Foreign hospital', (string) $this->client->getResponse()->getContent());
    }

    private function assertSide(string $side): void
    {
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame(sprintf('[data-testid="stats-benchmark-%s-scope"]', $side), 'My hospitals');
        self::assertSelectorTextContains(sprintf('[data-testid="stats-benchmark-%s-cases"]', $side), '12');
        // The whole page source, because the labels are also in the chart attributes (#3003).
        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Granted hospital', $content);
        self::assertStringNotContainsString('Foreign hospital', $content);
    }
}
