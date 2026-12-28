<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Functional\Controller;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Application\Plugin\EncounterPluginLabels;
use App\Encounter\Domain\Entity\EncounterAccessGrant;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\Tests\Support\Security\PasswordLogin;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Encounter grant management on the hospital edit pages (ADR 028) and the beta gate of the encounter tools.
 *
 * Moved/covered:
 * - removing the hospital access removes the encounter grant →
 *   RevokeEncounterGrantsOnHospitalAccessLossTest::testDeletingHospitalGrantRemovesEncounterGrantAndAuditsIt (the
 *   delete form of the hospital page: HospitalAccessGrantAccessTest::testOwnerCanDeleteAccessGrant); the link from
 *   the hospital edit pages → ::testTheHospitalAccessPageLinksTheEncounterGrantsOnlyWithTheBetaRole;
 * - `/encounter` without the beta role (#1886): the route was removed (::testOldEncounterPageIsGone), the 403 came
 *   from another rule; the beta gate is checked on `/tools/encounter-assignments` instead;
 * - tool keys, routes, categories and the beta flag of the encounter tools →
 *   AssignmentConflictToolProviderTest, EncounterToolProviderTest (ED visit plugin) and DataPrepToolProviderTest.
 */
#[ResetDatabase]
final class EncounterAccessGrantControllerTest extends WebTestCase
{
    use EncounterTestFixtures;

    public function testCandidatesAreHospitalMembersAndTheOwner(): void
    {
        $client = self::createClient();
        $owner = $this->user();
        $hospital = $this->hospital($owner);
        $this->hospitalGrant($hospital, $this->user(username: 'encounter-member'));
        $this->user(username: 'outsider');
        $admin = $this->admin();
        PasswordLogin::loginUser($client, $owner);

        $crawler = $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit/encounter-access/new');

        self::assertResponseIsSuccessful();
        $options = $crawler->filter('select[name="encounter_access_grant[user]"] option')->each(
            static fn ($option): string => trim($option->text()),
        );
        self::assertContains('encounter-member', $options);
        self::assertContains((string) $owner->getUsername(), $options, 'Owners may grant themselves case access.');
        self::assertNotContains('outsider', $options);
        self::assertNotContains((string) $admin->getUsername(), $options, 'An administrator without hospital access is no candidate.');
    }

    public function testOwnerGrantsCaseAccessToAHospitalMember(): void
    {
        $client = self::createClient();
        $owner = $this->user();
        $hospital = $this->hospital($owner);
        $member = $this->user();
        $this->hospitalGrant($hospital, $member);
        PasswordLogin::loginUser($client, $owner);
        $crawler = $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit/encounter-access/new');
        $form = $crawler->filter('form[name="encounter_access_grant"]')->form();
        $form['encounter_access_grant[user]'] = (string) $member->getId();
        $this->selectActions($form, [EncounterGrantAction::Review]);

        $client->submit($form);

        self::assertResponseRedirects('/hospitals/'.$hospital->getId().'/edit/encounter-access');
        self::assertSame([EncounterGrantAction::Review, EncounterGrantAction::ViewCases], $this->findEncounterGrant($hospital, $member)?->getActions());
    }

    public function testOwnerAddsAGrantForOnePluginNextToTheGrantForAllPlugins(): void
    {
        // A grant for one plugin stands next to the grant for all plugins; a second one for the same plugin is refused
        // (#2900). The plugin is fixed on creation: the edit page only shows it.
        $client = self::createClient();
        $owner = $this->user();
        $hospital = $this->hospital($owner);
        $member = $this->user();
        $this->hospitalGrant($hospital, $member);
        $this->encounterGrant($hospital, $member, [EncounterGrantAction::ViewCases]);
        $edLabel = self::getContainer()->get(EncounterPluginLabels::class)->installed()['ed_visit'];
        PasswordLogin::loginUser($client, $owner);
        $crawler = $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit/encounter-access/new');
        self::assertSame(['All plugins', $edLabel], \array_slice($crawler->filter('select[name="encounter_access_grant[pluginKey]"] option')->each(static fn ($option): string => trim($option->text())), 0, 2));
        $form = $crawler->filter('form[name="encounter_access_grant"]')->form();
        $form['encounter_access_grant[user]'] = (string) $member->getId();
        $form['encounter_access_grant[pluginKey]'] = 'ed_visit';
        $this->selectActions($form, [EncounterGrantAction::Review]);

        $client->submit($form);
        $client->followRedirect();
        $client->submit($form);

        self::assertResponseRedirects('/hospitals/'.$hospital->getId().'/edit/encounter-access/new', message: 'The second grant for the plugin is refused.');
        $pluginKeys = self::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT plugin_key FROM encounter_access_grant WHERE user_id = ? ORDER BY plugin_key NULLS FIRST', [$member->getId()]);
        self::assertSame([null, 'ed_visit'], $pluginKeys);
        $list = $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit/encounter-access');
        self::assertStringContainsString($edLabel, $list->filter('[data-test="encounter-grants-table"]')->text());
        $grantId = (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT id FROM encounter_access_grant WHERE plugin_key = ?', ['ed_visit']);
        $edit = $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit/encounter-access/'.$grantId);
        self::assertCount(0, $edit->filter('select[name="encounter_access_grant[pluginKey]"]'));
        self::assertStringContainsString($edLabel, $edit->filter('[data-test="encounter-grant-plugin"]')->text());
    }

    public function testTheGrantOfARemovedPluginIsListedAsNotInstalled(): void
    {
        $client = self::createClient();
        $owner = $this->user();
        $hospital = $this->hospital($owner);
        $member = $this->user();
        $this->hospitalGrant($hospital, $member);
        $this->encounterGrant($hospital, $member, [EncounterGrantAction::ViewCases], 'removed_plugin');
        PasswordLogin::loginUser($client, $owner);

        $crawler = $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit/encounter-access');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-test="encounter-grant-plugin-not-installed"]'));
        self::assertStringContainsString('removed_plugin', $crawler->filter('[data-test="encounter-grants-table"]')->text());
    }

    public function testUserWithoutHospitalAccessCannotReceiveAGrant(): void
    {
        $client = self::createClient();
        $owner = $this->user();
        $hospital = $this->hospital($owner);
        $outsider = $this->user();
        PasswordLogin::loginUser($client, $owner);
        $crawler = $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit/encounter-access/new');
        $token = $crawler->filter('input[name="encounter_access_grant[_token]"]')->attr('value');

        $client->request(Request::METHOD_POST, '/hospitals/'.$hospital->getId().'/edit/encounter-access/new', [
            'encounter_access_grant' => [
                'user' => (string) $outsider->getId(),
                'actions' => [EncounterGrantAction::ViewCases->value],
                '_token' => $token,
            ],
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertNull($this->findEncounterGrant($hospital, $outsider));
    }

    public function testGrantListShowsTheDisplayName(): void
    {
        $client = self::createClient();
        $owner = $this->user();
        $hospital = $this->hospital($owner);
        $this->caseMemberGrant($hospital);
        PasswordLogin::loginUser($client, $owner);

        $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit/encounter-access');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table a[title="@case-member"]', 'Carla Case');
        self::assertSelectorTextSame('table .avatar.avatar-xs', 'CC');
    }

    public function testEditTitleShowsTheDisplayName(): void
    {
        $client = self::createClient();
        $owner = $this->user();
        $hospital = $this->hospital($owner);
        $grant = $this->caseMemberGrant($hospital);
        PasswordLogin::loginUser($client, $owner);

        $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit/encounter-access/'.$grant->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.card-title', 'Carla Case');
    }

    public function testOwnerChangesTheActionsOfAGrant(): void
    {
        $client = self::createClient();
        $owner = $this->user();
        $hospital = $this->hospital($owner);
        $member = $this->user();
        $this->hospitalGrant($hospital, $member);
        $grant = $this->encounterGrant($hospital, $member, [EncounterGrantAction::Upload]);
        $base = '/hospitals/'.$hospital->getId().'/edit/encounter-access';
        PasswordLogin::loginUser($client, $owner);
        $form = $client->request(Request::METHOD_GET, $base.'/'.$grant->getId())->filter('form[name="encounter_access_grant"]')->form();
        $this->selectActions($form, [EncounterGrantAction::ViewCases]);

        $client->submit($form);

        self::assertResponseRedirects($base);
        self::assertSame([EncounterGrantAction::ViewCases], $this->findEncounterGrant($hospital, $member)?->getActions());
    }

    public function testOwnerRemovesAGrant(): void
    {
        $client = self::createClient();
        $owner = $this->user();
        $hospital = $this->hospital($owner);
        $member = $this->user();
        $this->hospitalGrant($hospital, $member);
        $grant = $this->encounterGrant($hospital, $member, [EncounterGrantAction::Upload]);
        $base = '/hospitals/'.$hospital->getId().'/edit/encounter-access';
        PasswordLogin::loginUser($client, $owner);
        $crawler = $client->request(Request::METHOD_GET, $base);

        $client->submit($crawler->filter('form[action$="/encounter-access/'.$grant->getId().'/delete"]')->form());

        self::assertResponseRedirects($base);
        self::assertNull($this->findEncounterGrant($hospital, $member));
    }

    public function testAdminManagesGrantsOfAnyHospital(): void
    {
        $client = self::createClient();
        $hospital = $this->hospital($this->user());
        PasswordLogin::loginUser($client, $this->admin());

        $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit/encounter-access');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-test="encounter-grants-empty"]');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function managementPages(): iterable
    {
        yield 'overview' => [''];
        yield 'new grant' => ['/new'];
    }

    #[DataProvider('managementPages')]
    public function testHospitalMemberCannotManageGrants(string $page): void
    {
        $client = self::createClient();
        $hospital = $this->hospital($this->user());
        $member = $this->user();
        $this->hospitalGrant($hospital, $member);
        $this->encounterGrant($hospital, $member, EncounterGrantAction::cases());
        PasswordLogin::loginUser($client, $member);

        $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit/encounter-access'.$page);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testOwnerWithoutBetaRoleCannotManageGrants(): void
    {
        $client = self::createClient();
        $owner = $this->user(['ROLE_USER', 'ROLE_PARTICIPANT']);
        $hospital = $this->hospital($owner);
        PasswordLogin::loginUser($client, $owner);

        $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit/encounter-access');

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    /**
     * @return iterable<string, array{list<string>, bool}>
     */
    public static function ownerRoles(): iterable
    {
        yield 'beta owner' => [['ROLE_USER', 'ROLE_PARTICIPANT', 'ROLE_ENCOUNTER_BETA'], true];
        yield 'owner without beta role' => [['ROLE_USER', 'ROLE_PARTICIPANT'], false];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('ownerRoles')]
    public function testTheHospitalAccessPageLinksTheEncounterGrantsOnlyWithTheBetaRole(array $roles, bool $linked): void
    {
        $client = self::createClient();
        $owner = $this->user($roles);
        $hospital = $this->hospital($owner);
        PasswordLogin::loginUser($client, $owner);

        $client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit/access');

        self::assertResponseIsSuccessful();
        self::assertSame($linked, str_contains((string) $client->getResponse()->getContent(), '/hospitals/'.$hospital->getId().'/edit/encounter-access'));
    }

    /**
     * @return iterable<string, array{'own'|'foreign', int}>
     */
    public static function foreignGrantUrls(): iterable
    {
        yield 'under the own hospital' => ['own', Response::HTTP_NOT_FOUND];
        yield 'under the foreign hospital' => ['foreign', Response::HTTP_FORBIDDEN];
    }

    /**
     * @param 'own'|'foreign' $urlHospital
     */
    #[DataProvider('foreignGrantUrls')]
    public function testAGrantOfAnotherHospitalCannotBeOpened(string $urlHospital, int $status): void
    {
        $client = self::createClient();
        $owner = $this->user();
        $hospitals = ['own' => $this->hospital($owner), 'foreign' => $this->hospital($this->user())];
        $foreignMember = $this->user();
        $this->hospitalGrant($hospitals['foreign'], $foreignMember);
        $foreignGrant = $this->encounterGrant($hospitals['foreign'], $foreignMember, [EncounterGrantAction::ViewCases]);
        PasswordLogin::loginUser($client, $owner);

        $client->request(Request::METHOD_GET, '/hospitals/'.$hospitals[$urlHospital]->getId().'/edit/encounter-access/'.$foreignGrant->getId());

        self::assertResponseStatusCodeSame($status);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function encounterToolUrls(): iterable
    {
        yield 'data preparation' => ['/tools/data-prep'];
        yield 'encounter review' => ['/tools/encounter-review'];
        yield 'assignment conflicts' => ['/tools/encounter-assignments'];
    }

    #[DataProvider('encounterToolUrls')]
    public function testEncounterToolsNeedTheBetaRole(string $url): void
    {
        $client = self::createClient();
        PasswordLogin::loginUser($client, $this->user(['ROLE_USER', 'ROLE_PARTICIPANT']));

        $client->request(Request::METHOD_GET, $url);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testToolsPageShowsNoEncounterToolWithoutTheBetaRole(): void
    {
        $client = self::createClient();
        PasswordLogin::loginUser($client, $this->user(['ROLE_USER', 'ROLE_PARTICIPANT']));

        $client->request(Request::METHOD_GET, '/tools');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-tool-key="indication_review"]');
        self::assertSelectorNotExists('[data-tool-key^="encounter_"]');
    }

    public function testToolsPageShowsTheEncounterToolsAsBetaToBetaUsers(): void
    {
        $client = self::createClient();
        PasswordLogin::loginUser($client, $this->user());

        $crawler = $client->request(Request::METHOD_GET, '/tools');

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['encounter_assignments', 'encounter_review', 'encounter_validation'],
            $crawler->filter('[data-tools-category="matching"] [data-tool-key^="encounter_"]')->each(static fn ($card): string => (string) $card->attr('data-tool-key')),
        );
        self::assertCount(4, $crawler->filter('[data-tool-key^="encounter_"] [data-testid="tools-card-beta"]'));
        self::assertSelectorExists('[data-tool-key="encounter_validation"] [data-testid="tools-card-link"][href="/tools/encounter-review?mode=validation"]');
        self::assertSelectorNotExists('[data-test="nav-encounter"]');
    }

    /** The pre-#1128 encounter page redirected to the Tools until v0.3 (#1160). */
    public function testOldEncounterPageIsGone(): void
    {
        $client = self::createClient();
        PasswordLogin::loginUser($client, $this->user());

        $client->request(Request::METHOD_GET, '/encounter');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    private function caseMemberGrant(Hospital $hospital): EncounterAccessGrant
    {
        $member = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'], 'username' => 'case-member', 'displayName' => 'Carla Case']);
        $this->hospitalGrant($hospital, $member);

        return $this->encounterGrant($hospital, $member, [EncounterGrantAction::ViewCases]);
    }

    /**
     * @param list<EncounterGrantAction> $actions
     */
    private function selectActions(Form $form, array $actions): void
    {
        $values = array_map(static fn (EncounterGrantAction $action): string => $action->value, $actions);
        /** @var list<ChoiceFormField> $checkboxes */
        $checkboxes = $form->get('encounter_access_grant[actions]');
        foreach ($checkboxes as $checkbox) {
            $value = $checkbox->availableOptionValues()[0];
            \in_array($value, $values, true) ? $checkbox->tick() : $checkbox->untick();
        }
    }
}
