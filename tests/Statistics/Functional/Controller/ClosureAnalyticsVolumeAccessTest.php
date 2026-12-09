<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\ClosureVolumeProjectionRebuildInterface;
use App\Tests\Statistics\Support\RebuildsClosureAnalysis;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class ClosureAnalyticsVolumeAccessTest extends WebTestCase
{
    use Factories;
    use RebuildsClosureAnalysis;

    public function testVolumeStaysInsideTheAuthorizedHospital(): void
    {
        $client = self::createClient();
        $owner = $this->login($client, [UserRole::USER, UserRole::PARTICIPANT]);
        $other = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT]]);
        $own = $this->seedClosure($owner, 'Own Volume Hospital', 'own-volume');
        $foreign = $this->seedClosure($other, 'Foreign Volume Hospital', 'foreign-volume');
        self::getContainer()->get(ClosureVolumeProjectionRebuildInterface::class)->rebuild();
        $own['intervalId'] = $this->analysisIntervalId($own['hospitalId'], 'own-volume');
        $foreign['intervalId'] = $this->analysisIntervalId($foreign['hospitalId'], 'foreign-volume');

        $client->request(Request::METHOD_GET, '/statistics/closure-analytics?scope=hospital&hospital='.$own['hospitalId'].'&period=all');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-closure-volume-burden-placeholder"]');
        $this->assertSelectorNotExists('[data-testid="stats-closure-volume"]');
        $this->assertSelectorTextNotContains('body', 'Foreign Volume Hospital');

        $client->request(Request::METHOD_GET, '/statistics/closure-analytics/volume-burden?scope=hospital&hospital='.$own['hospitalId'].'&period=all');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('turbo-frame#stats-closure-volume-burden [data-testid="stats-closure-kpi-deviation"]');
        $this->assertSelectorExists('turbo-frame#stats-closure-volume-burden [data-testid="stats-closure-kpi-share"]');
        $this->assertSelectorTextNotContains('body', 'Foreign Volume Hospital');

        $client->request(Request::METHOD_GET, '/statistics/closure-analytics/intervals/'.$foreign['intervalId']);
        $this->assertResponseStatusCodeSame(404);

        $client->request(Request::METHOD_GET, '/statistics/closure-analytics/intervals/'.$own['intervalId']);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-closure-volume-detail"]');
        $this->assertSelectorExists('[data-testid="stats-closure-volume-windows"]');
        $this->assertSelectorExists('[data-controller="closure-analytics-charts"]');
        $this->assertSelectorTextNotContains('body', 'Foreign Volume Hospital');
    }

    public function testShortClosureChartsExplainTheirValuesAndShowEverything(): void
    {
        $client = self::createClient();
        $owner = $this->login($client, [UserRole::USER, UserRole::PARTICIPANT]);
        $seed = $this->seedClosure($owner, 'Short Volume Hospital', 'short-volume');
        self::getContainer()->get(ClosureVolumeProjectionRebuildInterface::class)->rebuild();

        $client->request(Request::METHOD_GET, '/statistics/closure-analytics/intervals/'.$this->analysisIntervalId($seed['hospitalId'], 'short-volume'));
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="stats-closure-volume-chart-card"] .card-title', 'Assignments per hour');
        // #2356: the interval page has no analysis context, so the PNG export names the interval itself.
        foreach (['stats-closure-volume-chart-card', 'stats-closure-volume-ratio-card'] as $id) {
            $card = $client->getCrawler()->filter(\sprintf('[data-testid="%s"]', $id));
            self::assertCount(1, $card->filter('[data-testid="chart-card-download"]'), $id);
            self::assertMatchesRegularExpression('/ · \d{2}\.\d{2}\.\d{4} \d{2}:\d{2}$/', (string) $card->attr('data-chart-download-context-value'), $id);
        }
        $this->assertSelectorTextContains('[data-testid="stats-closure-volume-ratio-card"] .card-header', '100 % means as many assignments as usual');
        $this->assertSelectorExists('[data-testid="stats-closure-volume-chart-help"]');
        $this->assertSelectorExists('[data-testid="stats-closure-volume-ratio-help"]');
        $this->assertSelectorTextContains('[data-testid="stats-closure-volume-chart-help"]', 'weeks before the start');
        $this->assertSelectorTextContains('[data-testid="stats-closure-volume-ratio-help"]', 'The denominator is the expected value');
        $this->assertSelectorTextContains('[data-testid="stats-closure-volume-chart-legend"]', 'Blue background');
        $this->assertSelectorNotExists('[data-testid="stats-closure-volume-gap-hint"]');

        $payload = $this->chartPayload($client);
        self::assertNull($payload['volume']['gapIndex']);
        self::assertSame(6, $payload['volume']['closureStartIndex']);
        self::assertSame('Start', $payload['volume']['startMarkerLabel']);
        self::assertSame('End', $payload['volume']['endMarkerLabel']);
    }

    public function testFullDayClosureHidesItsMiddleExplicitly(): void
    {
        $client = self::createClient();
        $owner = $this->login($client, [UserRole::USER, UserRole::PARTICIPANT]);
        $seed = $this->seedClosure($owner, 'Long Volume Hospital', 'long-volume', '2026-05-01 10:00:00', '2026-05-02 10:00:00');
        self::getContainer()->get(ClosureVolumeProjectionRebuildInterface::class)->rebuild();

        $client->request(Request::METHOD_GET, '/statistics/closure-analytics/intervals/'.$this->analysisIntervalId($seed['hospitalId'], 'long-volume'));
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="stats-closure-volume-gap-hint"]', 'The 18 hours in between are hidden');

        $volume = $this->chartPayload($client)['volume'];
        self::assertSame(18, $volume['hiddenHours']);
        self::assertSame('18 h hidden', $volume['gapLabel']);
        self::assertCount(6 + 3 + 1 + 3 + 6, $volume['categories']);
        self::assertSame(9, $volume['gapIndex']);
    }

    /**
     * @return array<string, mixed>
     */
    private function chartPayload(KernelBrowser $client): array
    {
        $json = $client->getCrawler()->filter('[data-testid="stats-closure-volume-detail"] [data-closure-analytics-charts-payload-value]')->attr('data-closure-analytics-charts-payload-value');
        self::assertNotNull($json);
        $payload = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return $payload;
    }

    /**
     * @param list<string> $roles
     */
    private function login(KernelBrowser $client, array $roles): User
    {
        $user = UserFactory::createOne(['roles' => $roles]);
        $client->followRedirects(true);
        $client->loginUser($user);

        return $user;
    }

    /**
     * @return array{hospitalId: int, intervalId: int}
     */
    private function seedClosure(
        User $owner,
        string $hospitalName,
        string $groupId,
        string $startsAt = '2026-05-01 10:00:00',
        string $endsAt = '2026-05-01 12:00:00',
    ): array {
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => $hospitalName,
            'state' => $state,
            'dispatchArea' => $dispatch,
            'owner' => $owner,
            'createdBy' => $owner,
        ]);
        $speciality = SpecialityFactory::createOne();
        $department = DepartmentFactory::createOne();
        $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $owner]);
        $connection = self::getContainer()->get(Connection::class);
        $connection->insert('closure_interval', [
            'hospital_id' => $hospital->getId(),
            'import_id' => $import->getId(),
            'speciality_id' => $speciality->getId(),
            'department_id' => $department->getId(),
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'care_level' => 'emergency',
            'reason' => 'no_bed_capacity',
            'facility_kind' => 'clinic',
            'closure_unit' => $hospitalName.' unit',
            'source_group_id' => $groupId,
            'source_recorded_at' => '2026-05-01 09:00:00',
            'source_changed_at' => '2026-05-01 09:00:00',
        ]);

        $this->rebuildClosureAnalysis();

        return [
            'hospitalId' => (int) $hospital->getId(),
            'intervalId' => $this->analysisIntervalId((int) $hospital->getId(), $groupId),
        ];
    }

    private function analysisIntervalId(int $hospitalId, string $groupId): int
    {
        return (int) self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT ai.id FROM closure_analysis_interval ai WHERE ai.hospital_id = :hospital_id AND ai.source_group_id = :group_id',
            ['hospital_id' => $hospitalId, 'group_id' => $groupId],
        );
    }
}
