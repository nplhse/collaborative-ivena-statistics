<?php

declare(strict_types=1);

namespace App\Tests\Shared\Functional\Controller;

use App\Shared\Application\DataTable\DataTablePreferenceService;
use App\Shared\Domain\Entity\DataTablePreference;
use App\Shared\Infrastructure\Repository\DataTablePreferenceRepository;
use App\Statistics\ClosureAnalytics\UI\Twig\ClosureEventTableColumns;
use App\Statistics\ClosureAnalytics\UI\Twig\ClosureUnitTableColumns;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The preference form posts here: CSRF and table key, the posted fields that reach the service, and the redirect
 * back. Which query keys the redirect drops: `DataTablePreferenceReturnUrlTest`; how the service reconciles, keeps
 * and resets stored values: `Integration\Application\DataTablePreferenceServiceTest`. The table keys are real
 * registered tables of the Closure analytics (#1946).
 */
#[ResetDatabase]
final class DataTablePreferenceControllerTest extends WebTestCase
{
    use Factories;

    private const string RETURN_URL = '/statistics/closure-analytics/details?scope=public&sortBy=actualMinutes&orderBy=asc&columns=hospital&limit=100';

    private KernelBrowser $client;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        // The client comes first: it boots the kernel that the Foundry factories use.
        $this->client = self::createClient();
        $this->user = UserFactory::createOne(['username' => 'alice', 'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $this->client->loginUser($this->user);
    }

    public function testSavingStoresTheLayoutAndRedirectsBackToThePage(): void
    {
        $token = $this->csrfToken(ClosureEventTableColumns::PREFERENCE_KEY);

        $this->client->request(Request::METHOD_POST, '/account/data-table-preferences', [
            '_token' => $token,
            'tableKey' => ClosureEventTableColumns::PREFERENCE_KEY,
            'returnUrl' => self::RETURN_URL,
            'action' => 'save',
            'visibleColumns' => ['hospital', 'reasons'],
            'columnOrder' => ['reasons', 'hospital'],
            'pageSize' => '50',
        ]);

        self::assertResponseRedirects('/statistics/closure-analytics/details?scope=public&sortBy=actualMinutes&orderBy=asc');
        $configuration = $this->storedConfiguration(ClosureEventTableColumns::PREFERENCE_KEY);
        self::assertSame(50, $configuration['pageSize'] ?? null);
        self::assertSame(['reasons', 'hospital'], \array_slice((array) ($configuration['columnOrder'] ?? []), 0, 2));
    }

    public function testSavingStoresAPostedSort(): void
    {
        $token = $this->csrfToken(ClosureUnitTableColumns::PREFERENCE_KEY);

        $this->client->request(Request::METHOD_POST, '/account/data-table-preferences', [
            '_token' => $token,
            'tableKey' => ClosureUnitTableColumns::PREFERENCE_KEY,
            'returnUrl' => '/statistics/closure-analytics',
            'action' => 'save',
            'sortBy' => 'name',
            'orderBy' => 'asc',
        ]);

        $configuration = $this->storedConfiguration(ClosureUnitTableColumns::PREFERENCE_KEY);
        self::assertSame('name', $configuration['sortBy'] ?? null);
        self::assertSame('asc', $configuration['orderBy'] ?? null);
    }

    public function testAPageSizeThatIsNoNumberFallsBackToTheDefault(): void
    {
        $token = $this->csrfToken(ClosureEventTableColumns::PREFERENCE_KEY);
        $default = self::getContainer()->get(ClosureEventTableColumns::class)->preferenceSchema()->defaultPageSize;

        $this->client->request(Request::METHOD_POST, '/account/data-table-preferences', [
            '_token' => $token,
            'tableKey' => ClosureEventTableColumns::PREFERENCE_KEY,
            'action' => 'save',
            'pageSize' => 'many',
        ]);

        self::assertSame($default, $this->storedConfiguration(ClosureEventTableColumns::PREFERENCE_KEY)['pageSize'] ?? null);
    }

    #[DataProvider('resets')]
    public function testEachResetActionRedirectsBackWithoutTheKeysItResets(string $action, string $expectedLocation): void
    {
        $this->storePreference(ClosureEventTableColumns::PREFERENCE_KEY);
        $token = $this->csrfToken(ClosureEventTableColumns::PREFERENCE_KEY);

        $this->client->request(Request::METHOD_POST, '/account/data-table-preferences', [
            '_token' => $token,
            'tableKey' => ClosureEventTableColumns::PREFERENCE_KEY,
            'returnUrl' => self::RETURN_URL,
            'action' => $action,
        ]);

        self::assertResponseRedirects($expectedLocation);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function resets(): iterable
    {
        yield 'reset' => ['reset', '/statistics/closure-analytics/details?scope=public'];
        yield 'reset-columns' => ['reset-columns', '/statistics/closure-analytics/details?scope=public&sortBy=actualMinutes&orderBy=asc&limit=100'];
        yield 'reset-sort' => ['reset-sort', '/statistics/closure-analytics/details?scope=public&columns=hospital'];
    }

    public function testResetRemovesTheStoredPreference(): void
    {
        $this->storePreference(ClosureEventTableColumns::PREFERENCE_KEY);
        $token = $this->csrfToken(ClosureEventTableColumns::PREFERENCE_KEY);

        $this->client->request(Request::METHOD_POST, '/account/data-table-preferences', [
            '_token' => $token,
            'tableKey' => ClosureEventTableColumns::PREFERENCE_KEY,
            'action' => 'reset',
        ]);

        self::assertNull($this->storedPreference(ClosureEventTableColumns::PREFERENCE_KEY));
    }

    public function testAnInvalidCsrfTokenIsRejected(): void
    {
        $this->client->request(Request::METHOD_POST, '/account/data-table-preferences', [
            '_token' => 'invalid',
            'tableKey' => ClosureEventTableColumns::PREFERENCE_KEY,
        ]);

        self::assertResponseStatusCodeSame(403);
    }

    /** #1948: the token is checked before the table key, so a request without one cannot probe for table keys. */
    public function testAnUnknownTableWithoutTokenIsRejected(): void
    {
        $this->client->request(Request::METHOD_POST, '/account/data-table-preferences', [
            'tableKey' => 'unknown.table',
        ]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testAnUnknownTableWithAValidTokenIsNotFound(): void
    {
        $token = $this->csrfToken('unknown.table');

        $this->client->request(Request::METHOD_POST, '/account/data-table-preferences', [
            '_token' => $token,
            'tableKey' => 'unknown.table',
        ]);

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * The token lives in the session, so it is created inside a request of the signed-in client (the cheap
     * homepage) and the session is saved before the form is posted.
     */
    private function csrfToken(string $tableKey): string
    {
        $this->client->request(Request::METHOD_GET, '/');
        $requestStack = self::getContainer()->get('request_stack');
        $request = $this->client->getRequest();
        $requestStack->push($request);
        try {
            $token = self::getContainer()->get('security.csrf.token_manager')->getToken('data_table_preference_'.$tableKey)->getValue();
            $request->getSession()->save();

            return $token;
        } finally {
            $requestStack->pop();
        }
    }

    private function storePreference(string $tableKey): void
    {
        self::getContainer()->get(DataTablePreferenceService::class)->save($this->user, $tableKey, ['pageSize' => 50]);
    }

    /**
     * @return array<string, mixed>
     */
    private function storedConfiguration(string $tableKey): array
    {
        $preference = $this->storedPreference($tableKey);
        self::assertInstanceOf(DataTablePreference::class, $preference);

        return $preference->getConfiguration();
    }

    private function storedPreference(string $tableKey): ?DataTablePreference
    {
        self::getContainer()->get('doctrine')->getManager()->clear();

        return self::getContainer()->get(DataTablePreferenceRepository::class)->findForUserAndTable($this->user, $tableKey);
    }
}
