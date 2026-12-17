<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Navigation;

use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Domain\HospitalPermissionMask;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Content\Domain\Entity\Page;
use App\Content\Domain\Entity\PageTranslation;
use App\Content\Domain\Enum\PageKey;
use App\Content\Infrastructure\Factory\PageFactory;
use App\Shared\Application\Navigation\DTO\SitemapEntry;
use App\Shared\Application\Navigation\DTO\SitemapGroup;
use App\Shared\Application\Navigation\DTO\SitemapSection;
use App\Shared\Application\Navigation\SitemapProvider;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The sitemap built from the real providers of all contexts: which sections and entries the contexts add for
 * which user. How the sitemap arranges a navigation tree (sidebar groups, nesting, footer columns, pages listed
 * once, the sitemap not linking to itself) is covered at unit level:
 * Unit\Application\Navigation\SitemapProviderTest. The footer links come from the footer menu
 * (FooterNavigationTest), the page tree from Content (PageNavigationProviderTest).
 */
#[ResetDatabase]
final class SitemapProviderTest extends KernelTestCase
{
    use Factories;

    private const array PARTICIPANT = ['ROLE_USER', 'ROLE_PARTICIPANT'];

    private const array BETA = ['ROLE_USER', 'ROLE_PARTICIPANT', 'ROLE_ENCOUNTER_BETA'];

    private SitemapProvider $provider;

    private TokenStorageInterface $tokenStorage;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->provider = self::getContainer()->get(SitemapProvider::class);
        $this->tokenStorage = self::getContainer()->get(TokenStorageInterface::class);
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function sectionCases(): iterable
    {
        yield 'guest' => [[], ['blog', 'page-about', 'page-features', 'page-faq', 'footer-legal', 'footer-more', 'pages']];
        // The help column holds the glossary for every registered user (#1541).
        yield 'user' => [['ROLE_USER'], ['statistics', 'blog', 'page-faq', 'footer-project', 'footer-help', 'footer-legal', 'footer-more', 'pages']];
        yield 'participant' => [self::PARTICIPANT, ['explore', 'statistics', 'import', 'tools', 'blog', 'page-faq', 'footer-project', 'footer-help', 'footer-legal', 'footer-more', 'pages']];
    }

    /**
     * @param list<string> $roles
     * @param list<string> $expectedKeys
     */
    #[DataProvider('sectionCases')]
    public function testTheRolesDecideWhichSectionsAreListed(array $roles, array $expectedKeys): void
    {
        $this->seedContentPages();
        $this->signInWith($roles);

        $sections = $this->provider->getSections();

        self::assertSame($expectedKeys, $this->sectionKeys($sections));
    }

    /**
     * #1541: the help column lists the glossary for every registered user, the data catalog only for participants.
     *
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function helpCases(): iterable
    {
        yield 'user' => [['ROLE_USER'], ['Classifications']];
        yield 'participant' => [self::PARTICIPANT, ['Classifications', 'Data catalog']];
    }

    /**
     * @param list<string> $roles
     * @param list<string> $expectedLabels
     */
    #[DataProvider('helpCases')]
    public function testTheHelpColumnListsTheReferenceTheUserMayOpen(array $roles, array $expectedLabels): void
    {
        $this->seedContentPages();
        $this->signInWith($roles);

        $help = $this->section($this->provider->getSections(), 'footer-help');

        self::assertSame($expectedLabels, $this->labels(array_merge(...array_map(static fn (SitemapGroup $group): array => $group->entries, $help->groups))));
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function pageCases(): iterable
    {
        yield 'guest' => [[], ['Guides']];
        yield 'user' => [['ROLE_USER'], ['Members only', 'Guides']];
    }

    /**
     * @param list<string> $roles
     * @param list<string> $expectedLabels
     */
    #[DataProvider('pageCases')]
    public function testThePagesSectionListsThePagesTheUserMaySee(array $roles, array $expectedLabels): void
    {
        $this->seedContentPages();
        $this->signInWith($roles);

        $sections = $this->provider->getSections();

        self::assertSame($expectedLabels, $this->labels($this->section($sections, 'pages')->groups[0]->entries));
    }

    public function testAChildPageLinksToItsPath(): void
    {
        $this->seedContentPages();

        $sections = $this->provider->getSections();

        $guides = $this->section($sections, 'pages')->groups[0]->entries[0];
        self::assertStringEndsWith('/guides/child-page', (string) $guides->children[1]->url);
    }

    public function testStatisticsListsTheSidebarGroupsOfTheStatisticsContext(): void
    {
        $this->seedContentPages();
        $this->signInWith(['ROLE_USER']);

        $sections = $this->provider->getSections();

        $statistics = $this->section($sections, 'statistics');
        self::assertSame($this->url('app_stats_dashboard'), $statistics->url);
        self::assertSame(
            [null, 'Allocations', 'Comparisons', 'Capacity & closures', 'Own analyses', null],
            array_map(static fn (SitemapGroup $group): ?string => $group->label, $statistics->groups),
        );
    }

    /**
     * Exact labels of the Statistics menu; they belong in a future unit test of the Statistics navigation provider.
     */
    public function testStatisticsAreaListsItsMenuGroupsAndItems(): void
    {
        $this->seedContentPages();
        $this->signInWith(self::BETA);

        $sections = $this->provider->getSections();

        $statistics = $this->section($sections, 'statistics');
        $insights = $this->group($statistics, 'Allocations')->entries[0];
        self::assertSame(
            [
                'overview' => ['Overview', 'Reports', 'Top Lists'],
                'insights' => ['Insights', 'Overview', 'Dimensions', 'Comparison'],
                'dimensions' => ['Assignment', 'Departments', 'Indication groups', 'Indications', 'Infections', 'Occasions', 'Secondary transports', 'Specialities'],
                'closures' => ['Overview', 'Duration and time burden', 'Timeline drilldown', 'Groups and events', 'Constellations'],
                'last group' => ['Geographic flow', 'Hospitals'],
            ],
            [
                'overview' => $this->labels($statistics->groups[0]->entries),
                'insights' => [$insights->label, ...$this->labels($insights->children)],
                'dimensions' => $this->labels($insights->children[1]->children),
                'closures' => $this->labels($this->group($statistics, 'Capacity & closures')->entries[1]->children),
                'last group' => $this->labels($statistics->groups[\count($statistics->groups) - 1]->entries),
            ],
        );
    }

    /**
     * Exact labels of the Explore menu; they belong in a future unit test of the Allocation navigation provider.
     */
    public function testExploreAreaListsItsGroups(): void
    {
        $this->seedContentPages();
        $this->signInWith(self::PARTICIPANT);

        $sections = $this->provider->getSections();

        $explore = $this->section($sections, 'explore');
        self::assertSame([null, 'Cases', 'Organisation', 'Hospital structure', 'Features'], array_map(static fn (SitemapGroup $group): ?string => $group->label, $explore->groups));
        self::assertSame(['Hospitals', 'States', 'Dispatch Areas', 'Users'], $this->labels($this->group($explore, 'Organisation')->entries));
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function closureCases(): iterable
    {
        yield 'user' => [['ROLE_USER'], ['Forced assignments']];
        yield 'beta' => [self::BETA, ['Forced assignments', 'Closures']];
    }

    /**
     * @param list<string> $roles
     * @param list<string> $expectedLabels
     */
    #[DataProvider('closureCases')]
    public function testClosuresNeedTheBetaRole(array $roles, array $expectedLabels): void
    {
        $this->seedContentPages();
        $this->signInWith($roles);

        $sections = $this->provider->getSections();

        self::assertSame($expectedLabels, $this->labels($this->group($this->section($sections, 'statistics'), 'Capacity & closures')->entries));
    }

    public function testClosuresCarryNoBetaBadge(): void
    {
        $this->seedContentPages();
        $this->signInWith(self::BETA);

        $sections = $this->provider->getSections();

        $closures = $this->group($this->section($sections, 'statistics'), 'Capacity & closures')->entries[1];
        self::assertNull($closures->badge, 'Closure Analytics left the beta (#1350).');
    }

    /**
     * The ED visit plugin and, in the test environment, the inpatient_stay test bundle add their statistics pages.
     */
    public function testPluginsAddTheirPagesToClinicalData(): void
    {
        $this->seedContentPages();
        $this->signInWith(self::BETA);

        $sections = $this->provider->getSections();

        self::assertSame(
            ['Treatment data', 'Inpatient stays (test)'],
            $this->labels($this->group($this->section($sections, 'statistics'), 'Clinical data')->entries),
        );
    }

    /**
     * @return iterable<string, array{list<string>, list<list<string>>}>
     */
    public static function toolCases(): iterable
    {
        yield 'participant' => [self::PARTICIPANT, [['Indication review']]];
        yield 'beta' => [self::BETA, [['Assignment conflicts', 'ED match review', 'ED match validation', 'Indication review'], ['Encounter data preparation']]];
    }

    /**
     * @param list<string>       $roles
     * @param list<list<string>> $expectedLabels
     */
    #[DataProvider('toolCases')]
    public function testToolsListTheToolsOfTheContexts(array $roles, array $expectedLabels): void
    {
        $this->seedContentPages();
        $this->signInWith($roles);

        $sections = $this->provider->getSections();

        self::assertSame($expectedLabels, $this->toolLabels($sections));
    }

    /**
     * The export is a tool in its own category since #1633, not a section of its own. Owners also see the vehicle
     * and referring hospital reviews (ADR 054).
     */
    public function testAHospitalOwnerFindsTheExportAmongTheTools(): void
    {
        $this->seedContentPages();
        $owner = UserFactory::createOne(['roles' => self::PARTICIPANT]);
        HospitalFactory::createOne(['owner' => $owner]);
        $this->authenticate($owner);

        $sections = $this->provider->getSections();

        self::assertNotContains('export', $this->sectionKeys($sections));
        self::assertSame([['Indication review', 'Referring hospital review', 'Vehicle review'], ['Export allocations']], $this->toolLabels($sections));
        self::assertSame($this->url('app_tools_allocation_export'), $this->section($sections, 'tools')->groups[1]->entries[0]->url);
    }

    public function testAUserWithTheExportPermissionFindsTheExportAmongTheTools(): void
    {
        $this->seedContentPages();
        $owner = UserFactory::createOne(['roles' => self::PARTICIPANT]);
        $grantee = UserFactory::createOne(['roles' => self::PARTICIPANT]);
        HospitalAccessGrantFactory::createOne([
            'hospital' => HospitalFactory::createOne(['owner' => $owner]),
            'user' => $grantee,
            'permissions' => HospitalPermissionMask::fromPermissions([
                HospitalPermission::View,
                HospitalPermission::Export,
            ]),
        ]);
        $this->authenticate($grantee);

        $sections = $this->provider->getSections();

        self::assertSame([['Indication review'], ['Export allocations']], $this->toolLabels($sections));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function hiddenPageCases(): iterable
    {
        yield 'guest' => [[]];
        yield 'admin' => [['ROLE_USER', 'ROLE_ADMIN', 'ROLE_PARTICIPANT']];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('hiddenPageCases')]
    public function testAccountAdminAndLoginPagesAreNotListed(array $roles): void
    {
        $this->seedContentPages();
        $this->signInWith($roles);
        $hidden = ['app_login', 'app_register', 'app_forgot_password_request', 'app_settings_index', 'app_hospitals_index', 'app_admin_dashboard'];

        $urls = $this->allUrls($this->provider->getSections());

        self::assertSame([], array_intersect(array_map($this->url(...), $hidden), $urls));
    }

    public function testEveryUrlIsListedOnce(): void
    {
        $this->seedContentPages();
        $this->signInWith(self::BETA);

        $urls = $this->allUrls($this->provider->getSections(), withSectionUrls: false);

        self::assertSame(array_values(array_unique($urls)), $urls);
    }

    private function seedContentPages(): void
    {
        foreach ([PageKey::About, PageKey::Features, PageKey::Faq, PageKey::Imprint, PageKey::Privacy, PageKey::Terms] as $pageKey) {
            PageFactory::createOne([
                'title' => 'Page '.$pageKey->value,
                'slug' => $pageKey->value,
                'path' => '/'.$pageKey->value,
                'key' => $pageKey,
                'status' => PageTranslation::STATUS_PUBLISHED,
                'visibility' => Page::VISIBILITY_PUBLIC,
            ]);
        }

        $guidesParent = PageFactory::createOne([
            'title' => 'Guides',
            'slug' => 'guides',
            'path' => '/guides',
            'key' => null,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'sortOrder' => 1,
        ]);

        PageFactory::createOne([
            'title' => 'Custom guide',
            'slug' => 'custom-guide',
            'path' => '/guides/custom-guide',
            'parent' => $guidesParent,
            'key' => null,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'sortOrder' => 1,
        ]);

        PageFactory::createOne([
            'title' => 'Child page',
            'slug' => 'child-page',
            'path' => '/guides/child-page',
            'parent' => $guidesParent,
            'key' => null,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'sortOrder' => 2,
        ]);

        PageFactory::createOne([
            'title' => 'Members only',
            'slug' => 'members-only',
            'path' => '/members-only',
            'key' => null,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_AUTHENTICATED,
        ]);
    }

    /**
     * @param list<string> $roles an empty list stays a guest
     */
    private function signInWith(array $roles): void
    {
        if ([] !== $roles) {
            $this->authenticate(UserFactory::createOne(['roles' => $roles]));
        }
    }

    private function authenticate(User $user): void
    {
        $this->tokenStorage->setToken(new UsernamePasswordToken(
            $user,
            'main',
            $user->getRoles(),
        ));
    }

    /**
     * @param list<SitemapSection> $sections
     *
     * @return list<string>
     */
    private function sectionKeys(array $sections): array
    {
        return array_map(static fn (SitemapSection $section): string => $section->key, $sections);
    }

    /**
     * @param list<SitemapSection> $sections
     */
    private function section(array $sections, string $key): SitemapSection
    {
        foreach ($sections as $section) {
            if ($section->key === $key) {
                return $section;
            }
        }

        self::fail(\sprintf('Expected sitemap section "%s" to exist.', $key));
    }

    private function group(SitemapSection $section, string $label): SitemapGroup
    {
        foreach ($section->groups as $group) {
            if ($group->label === $label) {
                return $group;
            }
        }

        self::fail(\sprintf('Expected group "%s" in sitemap section "%s".', $label, $section->key));
    }

    /**
     * @param list<SitemapSection> $sections
     *
     * @return list<list<string>>
     */
    private function toolLabels(array $sections): array
    {
        return array_map(fn (SitemapGroup $group): array => $this->labels($group->entries), $this->section($sections, 'tools')->groups);
    }

    /**
     * @param list<SitemapEntry> $entries
     *
     * @return list<string>
     */
    private function labels(array $entries): array
    {
        return array_map(static fn (SitemapEntry $entry): string => $entry->label, $entries);
    }

    /**
     * @param list<SitemapSection> $sections
     *
     * @return list<string>
     */
    private function allUrls(array $sections, bool $withSectionUrls = true): array
    {
        $urls = [];
        $collect = static function (array $entries) use (&$collect, &$urls): void {
            /** @var list<SitemapEntry> $entries */
            foreach ($entries as $entry) {
                if (null !== $entry->url) {
                    $urls[] = $entry->url;
                }

                $collect($entry->children);
            }
        };

        foreach ($sections as $section) {
            if ($withSectionUrls && null !== $section->url) {
                $urls[] = $section->url;
            }

            foreach ($section->groups as $group) {
                $collect($group->entries);
            }
        }

        return $urls;
    }

    private function url(string $route): string
    {
        return self::getContainer()->get(UrlGeneratorInterface::class)->generate($route);
    }
}
