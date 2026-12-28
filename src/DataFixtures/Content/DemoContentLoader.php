<?php

declare(strict_types=1);

namespace App\DataFixtures\Content;

use App\Content\Domain\Entity\Page;
use App\Content\Domain\Entity\PageTranslation;
use App\Content\Domain\Enum\PageKey;
use App\Content\Domain\Enum\PageType;
use App\Content\Domain\Enum\PostStatus;
use App\Content\Infrastructure\Factory\PageFactory;
use App\Content\Infrastructure\Factory\PostCategoryFactory;
use App\Content\Infrastructure\Factory\PostCommentFactory;
use App\Content\Infrastructure\Factory\PostFactory;
use App\Content\Infrastructure\Factory\PostTagFactory;
use App\Statistics\Domain\Entity\SavedExplorerView;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisViewVisibility;
use App\Statistics\Infrastructure\Repository\SavedExplorerViewRepository;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\Clock\Clock;

final class DemoContentLoader
{
    /** @var array<int, string> path of each help page by object id, to build the paths of its articles */
    private array $helpPaths = [];

    public function __construct(
        private readonly SavedExplorerViewRepository $savedExplorerViewRepository,
    ) {
    }

    public function load(): void
    {
        $this->loadPages();
        $this->loadBlog();
    }

    private function loadPages(): void
    {
        $this->loadHomepage();

        PageFactory::new()->withoutAutorefresh()->create([
            'title' => 'Imprint',
            'slug' => 'imprint',
            'path' => '/imprint',
            'key' => PageKey::Imprint,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'sortOrder' => 100,
            'content' => [
                [
                    'type' => 'headline',
                    'enabled' => true,
                    'data' => ['text' => 'Service provider', 'level' => 'h2', 'align' => 'left', 'spacingBefore' => 'none', 'spacingAfter' => 'md'],
                ],
                [
                    'type' => 'richtext',
                    'enabled' => true,
                    'data' => [
                        'html' => '<pre>Collaborative IVENA Statistics Demo
12 Sample Street
60311 Frankfurt am Main
Germany</pre><p><strong>Contact:</strong> <a href="mailto:demo@example.org">demo@example.org</a></p>',
                    ],
                ],
            ],
        ]);

        PageFactory::new()->withoutAutorefresh()->create([
            'title' => 'Terms & Conditions',
            'slug' => 'terms-conditions',
            'path' => '/terms-conditions',
            'key' => PageKey::Terms,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'sortOrder' => 90,
            'content' => [
                [
                    'type' => 'richtext',
                    'enabled' => true,
                    'data' => [
                        'html' => '<p>Use of this platform requires acceptance of the collaborative IVENA statistics participation terms.</p>'
                            .'<h2>Goals</h2><ul>'
                            .'<li>Operate a shared platform for emergency care research based on IVENA allocation data.</li>'
                            .'<li>Enable benchmarking against aggregated hospital clusters.</li>'
                            .'<li>Support quality assurance within participating hospitals.</li></ul>'
                            .'<h2>Participation</h2><p>Participating hospitals import their own IVENA exports. '
                            .'Direct access to raw database exports is not provided. Competitive comparisons between named competitors are not permitted.</p>',
                    ],
                ],
            ],
        ]);

        $about = $this->createPage([
            'title' => 'About us',
            'slug' => 'about-us',
            'path' => '/about-us',
            'key' => PageKey::About,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'sortOrder' => 10,
            'content' => [
                [
                    'type' => 'headline',
                    'enabled' => true,
                    'data' => ['text' => 'About Collaborative IVENA Statistics', 'level' => 'h2', 'align' => 'left', 'spacingBefore' => 'none', 'spacingAfter' => 'md'],
                ],
                [
                    'type' => 'richtext',
                    'enabled' => true,
                    'data' => [
                        'html' => '<p>Emergency medical services are among the largest referrers to emergency departments, yet large-scale analyses of EMS patient characteristics remain rare. '
                            .'Since 2017, the web-based IVENA system has been used to register EMS patients digitally at acute care hospitals across Germany.</p>'
                            .'<p>Each allocation produces a pseudonymised dataset without patient names or identifiers, with age, urgency, speciality, clinical flags, and requested resources such as resuscitation room or cath lab capacity.</p>',
                    ],
                ],
                [
                    'type' => 'highlight',
                    'enabled' => true,
                    'data' => [
                        'variant' => 'info',
                        'title' => 'Collaborative research',
                        'html' => '<p>This platform merges IVENA allocation data from many hospitals to enable shared statistics and dedicated analyses for emergency care research questions.</p>',
                        'iconMode' => 'auto',
                    ],
                ],
                [
                    'type' => 'quote',
                    'enabled' => true,
                    'data' => ['text' => 'Better data together — understanding EMS allocations at scale.'],
                ],
            ],
        ]);

        PageFactory::new()->withoutAutorefresh()->create([
            'title' => 'FAQ',
            'slug' => 'faq',
            'path' => '/faq',
            'key' => PageKey::Faq,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'sortOrder' => 50,
            'content' => [
                [
                    'type' => 'headline',
                    'enabled' => true,
                    'data' => ['text' => 'How do I import IVENA data?', 'level' => 'h2', 'align' => 'left', 'spacingBefore' => 'none', 'spacingAfter' => 'md'],
                ],
                [
                    'type' => 'richtext',
                    'enabled' => true,
                    'data' => [
                        'html' => '<p>Export allocations from IVENA as CSV (recommended: quarterly batches of up to 5,000–10,000 rows). '
                            .'Then open <strong>Imports → Create New Import</strong>, select your hospital, upload the file, and start processing.</p>',
                    ],
                ],
                [
                    'type' => 'cta',
                    'enabled' => true,
                    'data' => [
                        'headline' => 'Need the full participation guide?',
                        'buttonLabel' => 'Read the import documentation',
                        'buttonUrl' => '/faq',
                    ],
                ],
                [
                    'type' => 'headline',
                    'enabled' => true,
                    'data' => ['text' => 'Common issues', 'level' => 'h2', 'align' => 'left', 'spacingBefore' => 'md', 'spacingAfter' => 'sm'],
                ],
                [
                    'type' => 'accordion',
                    'enabled' => true,
                    'data' => [
                        'items' => [
                            [
                                'title' => 'The IVENA export fails',
                                'html' => '<p>Reduce the date range and export quarter by quarter.</p>',
                                'openByDefault' => true,
                            ],
                            [
                                'title' => 'The import takes a long time',
                                'html' => '<p>Large CSV files need more processing time. Use the status page to monitor progress.</p>',
                                'openByDefault' => false,
                            ],
                            [
                                'title' => 'Some rows were rejected',
                                'html' => '<p>The import pipeline validates plausibility. Rejected rows are listed in the import report.</p>',
                                'openByDefault' => false,
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        PageFactory::new()->withoutAutorefresh()->create([
            'title' => 'Features',
            'slug' => 'features',
            'path' => '/features',
            'key' => PageKey::Features,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'sortOrder' => 20,
            'content' => [
                [
                    'type' => 'richtext',
                    'enabled' => true,
                    'data' => [
                        'html' => '<h2>Platform features</h2><ul>'
                            .'<li>IVENA CSV import with validation and reporting</li>'
                            .'<li>Interactive statistics and benchmarking dashboards</li>'
                            .'<li>Hospital-scoped access control for associated users</li></ul>',
                    ],
                ],
            ],
        ]);

        $this->subpage($about, 'Participating hospitals', 'participating-hospitals', 0, Page::VISIBILITY_AUTHENTICATED,
            '<p>Hospitals that share their IVENA allocation data with the platform. Visible to signed-in users only.</p>');

        $this->loadGuidePages();
        $this->loadHelpPages();
    }

    /** The public start page (#433), without images because the demo has no media files. */
    private function createAgeBySexView(): int
    {
        $title = 'Age groups by sex';
        $view = new SavedExplorerView(
            slug: null,
            title: $title,
            category: 'My views',
            configJson: [
                'schemaVersion' => 5,
                'dataSource' => 'allocations',
                'query' => [
                    'scope' => ['group' => 'public', 'detail' => null],
                    'period' => ['type' => 'all', 'year' => null, 'quarter' => null, 'month' => null],
                    'hospitalPopulation' => 'participating',
                    'referenceHospitals' => [],
                    'metrics' => ['allocation_count'],
                    'visualMetric' => 'allocation_count',
                    'measure' => null,
                    'rows' => ['dimension' => 'age_group', 'grain' => 'total'],
                    'columns' => ['dimension' => 'gender', 'grain' => 'total'],
                    'filters' => [],
                ],
                'presentation' => ['chartType' => 'grouped_bar', 'tableLayout' => 'matrix', 'chartRowLimit' => 'all'],
                'title' => $title,
            ],
            visibility: AnalysisViewVisibility::Public,
        );
        $view->setCreatedBy(UserFactory::find(['username' => 'admin']));
        $this->savedExplorerViewRepository->save($view);

        return (int) $view->getId();
    }

    private function loadHomepage(): void
    {
        $this->createPage([
            'title' => 'Home',
            'slug' => 'home',
            'path' => '/home',
            'key' => PageKey::Home,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'sortOrder' => 0,
            'content' => [
                ['type' => 'hero', 'enabled' => true, 'shaded' => true, 'data' => [
                    'title' => 'Research Together.',
                    'text' => 'Together we develop emergency care statistics based on IVENA allocation data.',
                    'buttonLabel' => 'Sign in',
                    'buttonUrl' => '/login',
                    'secondaryButtonLabel' => 'Register',
                    'secondaryButtonUrl' => '/register',
                ]],
                ['type' => 'key_figures', 'enabled' => true, 'data' => [
                    'figure1' => 'allocations',
                    'figure2' => 'hospitals',
                    'figure3' => 'users',
                    'figure4' => 'imports',
                ]],
                ['type' => 'statistic', 'enabled' => true, 'data' => [
                    'title' => 'Age and sex of the patients',
                    'text' => 'Allocations of all participating hospitals.',
                    'viewId' => $this->createAgeBySexView(),
                ]],
                ['type' => 'features', 'enabled' => true, 'shaded' => true, 'data' => [
                    'title' => 'Core platform strengths',
                    'text' => 'What participating hospitals can do with their allocation data.',
                    'layout' => 'grid',
                    'items' => [
                        ['icon' => 'tabler:building-hospital', 'title' => 'Hospital-centered workflows', 'text' => 'Participating sites manage their hospitals and import their own allocation exports.'],
                        ['icon' => 'tabler:compass', 'title' => 'Explore data', 'text' => 'Inspect records with filters for urgency, transport and clinical characteristics.'],
                        ['icon' => 'tabler:chart-area-line', 'title' => 'Statistics and benchmarking', 'text' => 'See distributions and trends, and compare a hospital with aggregated peer groups.'],
                        ['icon' => 'tabler:free-rights', 'title' => 'Independent and non-commercial', 'text' => 'The initiative is run by an independent clinical research network.'],
                    ],
                ]],
                ['type' => 'headline', 'enabled' => true, 'data' => ['text' => 'About us', 'level' => 'h2', 'align' => 'center', 'spacingBefore' => 'none', 'spacingAfter' => 'md']],
                ...$this->richtext('<p>Collaborative IVENA Statistics brings together the allocation data of many hospitals for research into emergency care. <a href="/about-us">More about the project</a></p>'),
            ],
        ]);
    }

    /**
     * The help section (#596): start page with search and topics, main topics and articles with headings for the
     * outline. Some articles have a help key for links from the application.
     */
    private function loadHelpPages(): void
    {
        $help = $this->createPage([
            'title' => 'Help',
            'slug' => 'help',
            'path' => '/help',
            'key' => PageKey::Help,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'sortOrder' => 40,
            'content' => [
                ...$this->richtext('<p>Guides and answers for working with Collaborative IVENA Statistics, from your first import to the benchmark charts.</p>'),
                ['type' => 'help_search', 'enabled' => true, 'data' => []],
                ['type' => 'help_topics', 'enabled' => true, 'data' => []],
            ],
        ]);

        $start = $this->helpArticle($help, 'Getting started', 'getting-started', 0, null,
            '<p>Everything you need before your first import.</p>', 'tabler:compass');
        $this->helpArticle($start, 'Creating your account', 'creating-your-account', 0, 'start.account',
            '<h2>Register</h2><p>Open the registration page, enter your work email address and choose a password. Confirm the email we send you.</p>'
            .'<h2>Complete your profile</h2><p>Add your name and your role in the emergency department so other participants know who you are.</p>');
        $this->helpArticle($start, 'Requesting access to your hospital', 'hospital-access', 1, 'start.hospital_access',
            '<h2>Send a request</h2><p>Open <strong>My hospitals</strong> and choose <strong>Request assignment</strong>. Pick your hospital and tell us your relation to it.</p>'
            .'<h2>What happens next</h2><p>An administrator reviews the request and grants access or ownership. You get a notification with the decision.</p>');

        $import = $this->helpArticle($help, 'Importing data', 'importing-data', 1, null,
            '<p>How IVENA exports become statistics.</p>', 'tabler:file-import');
        $this->helpArticle($import, 'Preparing the IVENA export', 'preparing-the-export', 0, 'import.export',
            '<h2>Choose the period</h2><p>Export one quarter at a time; larger periods may time out in IVENA.</p>'
            .'<h2>Keep the default columns</h2><p>The import expects the default column set of the IVENA allocation export as a CSV file.</p>');
        $this->helpArticle($import, 'Understanding rejected rows', 'rejected-rows', 1, 'import.rejects',
            '<h2>Why rows are rejected</h2><p>Rows that fail the plausibility checks are rejected, for example a missing arrival time or an unknown department code.</p>'
            .'<h2>Fixing rejected rows</h2><p>Correct the rows in IVENA and import the file again. The import report lists every rejected row with its reason.</p>',
            readMore: ['/help/importing-data/preparing-the-export', '/help/statistics/analysis-explorer']);

        $statistics = $this->helpArticle($help, 'Statistics and benchmarking', 'statistics', 2, null,
            '<p>Explore your allocations and compare them with aggregated peer groups.</p>', 'tabler:chart-bar');
        $this->helpArticle($statistics, 'Using the analysis explorer', 'analysis-explorer', 0, 'statistics.explorer',
            '<h2>Filters and scope</h2><p>Choose the period, the hospitals and the dimension you want to analyse. Saved views keep your settings.</p>'
            .'<h2>Reading the results</h2><p>Tables and charts show counts and shares; missing values are listed separately.</p>');
        $this->helpArticle($statistics, 'Reading the benchmark charts', 'benchmark-charts', 1, 'statistics.benchmarks',
            '<h2>Comparison groups</h2><p>Each chart shows your hospital next to the median of its comparison group by state, dispatch area or cohort.</p>');
    }

    /**
     * @param list<string> $readMore paths for a "Learn more" block at the end (#1590)
     */
    private function helpArticle(Page $parent, string $title, string $slug, int $sortOrder, ?string $helpKey, string $html, ?string $icon = null, array $readMore = []): Page
    {
        $parentPath = $this->helpPaths[spl_object_id($parent)] ?? '/help';
        $path = $parentPath.'/'.$slug;

        $article = $this->createPage([
            'title' => $title,
            'slug' => $slug,
            'path' => $path,
            'parent' => $parent,
            'type' => PageType::Help,
            'helpKey' => $helpKey,
            'icon' => $icon,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'sortOrder' => $sortOrder,
            'content' => [] === $readMore ? $this->richtext($html) : [...$this->richtext($html), [
                'type' => 'read_more',
                'enabled' => true,
                'data' => ['items' => array_map(static fn (string $url): array => ['linkUrl' => $url], $readMore)],
            ]],
        ]);
        $this->helpPaths[spl_object_id($article)] = $path;

        return $article;
    }

    /**
     * A nested user guide, so the page navigation shows several levels.
     */
    private function loadGuidePages(): void
    {
        $guide = $this->createPage([
            'title' => 'User guide',
            'slug' => 'guide',
            'path' => '/guide',
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'sortOrder' => 30,
            'content' => $this->richtext('<p>How to work with Collaborative IVENA Statistics, from the first import to the benchmark charts.</p>'),
        ]);

        $this->subpage($guide, 'Getting started', 'getting-started', 0, Page::VISIBILITY_PUBLIC,
            '<p>Request an account, ask your hospital owner for access, and open the statistics dashboard.</p>');

        $import = $this->subpage($guide, 'Importing data', 'importing-data', 1, Page::VISIBILITY_PUBLIC,
            '<p>Upload IVENA allocation exports as CSV files and follow their processing on the import page.</p>');
        $this->subpage($import, 'Preparing the IVENA export', 'preparing-the-export', 0, Page::VISIBILITY_PUBLIC,
            '<p>Export one quarter at a time and keep the default column set of the IVENA allocation export.</p>');
        $rejects = $this->subpage($import, 'Handling rejected rows', 'rejected-rows', 1, Page::VISIBILITY_PUBLIC,
            '<p>Rows that fail the plausibility checks are listed in the import report. Fix them in IVENA and import the file again.</p>');
        $this->subpage($rejects, 'Common rejection reasons', 'rejection-reasons', 0, Page::VISIBILITY_PUBLIC,
            '<p>Missing arrival time, unknown department code, or an age outside the plausible range.</p>');

        $statistics = $this->subpage($guide, 'Statistics and benchmarking', 'statistics', 2, Page::VISIBILITY_PUBLIC,
            '<p>Compare your allocations with aggregated peer groups by state, dispatch area or hospital cohort.</p>');
        $this->subpage($statistics, 'Reading the benchmark charts', 'benchmark-charts', 0, Page::VISIBILITY_AUTHENTICATED,
            '<p>Each chart shows your hospital next to the median of its comparison group. Visible to signed-in users only.</p>');
    }

    private function subpage(Page $parent, string $title, string $slug, int $sortOrder, string $visibility, string $html): Page
    {
        return $this->createPage([
            'title' => $title,
            'slug' => $slug,
            'parent' => $parent,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => $visibility,
            'sortOrder' => $sortOrder,
            'content' => $this->richtext($html),
        ]);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createPage(array $attributes): Page
    {
        $page = PageFactory::new()->withoutAutorefresh()->create($attributes);
        if (!$page instanceof Page) {
            throw new \LogicException('PageFactory did not create a page.');
        }

        return $page;
    }

    /**
     * @return list<array{type: string, enabled: bool, data: array{html: string}}>
     */
    private function richtext(string $html): array
    {
        return [['type' => 'richtext', 'enabled' => true, 'data' => ['html' => $html]]];
    }

    private function loadBlog(): void
    {
        $devlog = PostCategoryFactory::new()->withoutAutorefresh()->create(['name' => 'Devlog', 'slug' => 'devlog']);
        $news = PostCategoryFactory::new()->withoutAutorefresh()->create(['name' => 'News', 'slug' => 'news']);
        $platform = PostCategoryFactory::new()->withoutAutorefresh()->create(['name' => 'Platform', 'slug' => 'platform']);
        $research = PostCategoryFactory::new()->withoutAutorefresh()->create(['name' => 'Research', 'slug' => 'research']);

        $tagRelease = PostTagFactory::new()->withoutAutorefresh()->create(['name' => 'Release', 'slug' => 'release']);
        $tagStatistics = PostTagFactory::new()->withoutAutorefresh()->create(['name' => 'Statistics', 'slug' => 'statistics']);
        $tagImport = PostTagFactory::new()->withoutAutorefresh()->create(['name' => 'Import', 'slug' => 'import']);
        $tagBenchmarking = PostTagFactory::new()->withoutAutorefresh()->create(['name' => 'Benchmarking', 'slug' => 'benchmarking']);
        $tagCollaboration = PostTagFactory::new()->withoutAutorefresh()->create(['name' => 'Collaboration', 'slug' => 'collaboration']);

        $admin = UserFactory::find(['username' => 'admin']);
        $foo = UserFactory::find(['username' => 'foo']);

        $posts = [
            [
                'title' => 'The coffee was still warm when the first emails of the day arrived.',
                'slug' => 'coffee-still-warm-first-emails',
                'content' => '<p>After months of groundwork, the first alpha of Collaborative IVENA Statistics is available to a small group of participating hospitals. '
                    .'The goal is not a polished product launch, but a working proof of concept that shows how IVENA allocation exports can be merged, validated, and explored in one shared environment.</p>'
                    .'<p>At this stage, the platform focuses on the essentials: secure hospital-scoped access, CSV import with reporting, and a first set of overview statistics. '
                    .'Several features are deliberately limited, including email notifications, large-scale import batches, and advanced benchmarking views.</p>'
                    .'<p>Early feedback from emergency department coordinators has already highlighted where the workflow feels intuitive and where more guidance is needed. '
                    .'In particular, hospitals asked for clearer import status pages and simpler explanations when rows are rejected during validation.</p>'
                    .'<p>We are treating this release as a learning phase. Participating sites can experiment with quarterly exports, compare their own trends over time, and help us prioritise the next development steps.</p>'
                    .'<p>If you are part of the pilot group, thank you for testing the platform under real operational conditions. Your comments directly shape what we build next.</p>',
                'category' => $news,
                'tags' => [$tagRelease, $tagCollaboration],
                'status' => PostStatus::PUBLISHED,
            ],
            [
                'title' => 'Sometimes the shortest walk home takes the longest.',
                'slug' => 'shortest-walk-home-takes-longest',
                'content' => '<p>One of the first pain points after importing several thousand allocations was the time required to load the overview dashboard. '
                    .'Repeated aggregate queries across large fact tables made the page feel sluggish, especially when users switched between hospitals or date ranges.</p>'
                    .'<p>We merged several redundant database queries and introduced materialised views for the most common overview metrics. '
                    .'The result is a much snappier experience: median load time on the overview page dropped by roughly 80% in our internal benchmarks.</p>'
                    .'<p>Behind the scenes, the statistics module now reads from pre-aggregated projections instead of scanning raw allocation rows for every chart refresh. '
                    .'This also reduces database load during peak usage in the morning, when many coordinators review the previous day\'s figures.</p>'
                    .'<p>There is still room for improvement on deeply filtered analyses and long historical ranges. '
                    .'Those views will be addressed in a follow-up iteration once the new projection pipeline has proven stable in production-like fixture volumes.</p>'
                    .'<p>For now, the performance gain should make daily monitoring far more practical, even for hospitals with high allocation throughput.</p>'
                    .'<p>We will publish more technical detail on the projection design in a later post once the rebuild command and monitoring hooks are fully documented.</p>',
                'category' => $devlog,
                'tags' => [$tagStatistics, $tagRelease],
                'status' => PostStatus::PUBLISHED,
            ],
            [
                'title' => 'She left the window open just enough to hear the rain.',
                'slug' => 'window-open-enough-to-hear-rain',
                'content' => '<p>Data quality during IVENA imports depends on dozens of small normalisation rules. '
                    .'When dispatch area names or department labels differ slightly between exports, rows used to fail validation even though the underlying clinical meaning was clear.</p>'
                    .'<p>Recent changes improve matching for dispatch areas, assessment fields, and department mappings. '
                    .'The import pipeline now applies a consistent normalisation layer before plausibility checks run, which reduces false rejections without weakening data integrity.</p>'
                    .'<p>Hospitals that regularly import quarterly batches should see fewer unexplained rejections in the import report. '
                    .'Where a value still cannot be mapped, the report now includes more context so coordinators can fix source data or request a reference update.</p>'
                    .'<p>We also tightened logging around edge cases such as missing secondary transport flags and ambiguous speciality codes. '
                    .'That makes it easier for support staff to trace a rejected row back to the exact validation rule.</p>'
                    .'<p>These improvements are especially relevant for sites joining the collaborative network with historical exports spanning several years.</p>',
                'category' => $platform,
                'tags' => [$tagImport, $tagCollaboration],
                'status' => PostStatus::PUBLISHED,
            ],
            [
                'title' => 'There is a particular quiet in cities just before sunrise.',
                'slug' => 'quiet-in-cities-before-sunrise',
                'content' => '<p>Benchmarking has been one of the most requested capabilities since the project started. '
                    .'Hospitals want to understand how their allocation patterns compare to aggregated peer groups without exposing identifiable competitor data.</p>'
                    .'<p>The new statistics explorer adds configurable analyses with saved scopes, filters for urgency and speciality, and first benchmarking views that compare a hospital against size-based clusters.</p>'
                    .'<p>Benchmarks compare a hospital with aggregated peer groups. Explore still shows individual pseudonymised allocations of all participating hospitals, and a named reference hospital appears only where its owner has granted benchmarking access.</p>'
                    .'<p>Early testers used the explorer to review seasonal shifts in paediatric transfers and to monitor how often specific clinical flags appear in high-urgency cases. '
                    .'Those workflows informed default chart presets and the layout of the filter panel.</p>'
                    .'<p>We plan to extend benchmarking with additional cluster dimensions and export options for research working groups. '
                    .'Feedback on which comparisons are clinically meaningful is very welcome.</p>'
                    .'<p>This release marks a major step from a pure import repository towards an analysis platform that supports quality assurance and collaborative research questions.</p>'
                    .'<p>Documentation for the explorer will be expanded in the FAQ over the coming weeks.</p>',
                'category' => $platform,
                'tags' => [$tagBenchmarking, $tagStatistics],
                'status' => PostStatus::PUBLISHED,
            ],
            [
                'title' => 'He kept the old map folded in the back pocket of his coat.',
                'slug' => 'old-map-folded-in-coat-pocket',
                'content' => '<p>In early 2021, members of a regional emergency medicine working group began discussing how rarely EMS allocation data is analysed at scale. '
                    .'Individual hospitals held rich IVENA exports, but there was no infrastructure to combine them responsibly for collaborative research.</p>'
                    .'<p>The idea behind Collaborative IVENA Statistics grew out of those conversations: a shared platform where participating hospitals retain control over their own data while contributing to shared aggregate analyses.</p>'
                    .'<p>Initial prototypes focused on import mechanics and reference data alignment across sites with different IVENA configuration histories. '
                    .'Even simple questions, such as comparing urgency distributions between urban and rural catchment areas, required substantial normalisation work.</p>'
                    .'<p>Today the project spans multiple hospitals and continues to be shaped by clinicians, coordinators, and data staff who use the platform in parallel with their daily operations.</p>'
                    .'<p>This draft post will be expanded with a fuller project timeline once the public about page is updated.</p>',
                'category' => $research,
                'tags' => [$tagCollaboration],
                'status' => PostStatus::DRAFT,
            ],
        ];

        foreach ($posts as $postData) {
            $post = PostFactory::new()->withoutAutorefresh()->create([
                'title' => $postData['title'],
                'slug' => $postData['slug'],
                'content' => $postData['content'],
                'category' => $postData['category'],
                'tags' => $postData['tags'],
                'status' => $postData['status'],
                'publishedAt' => Clock::get()->now()->modify('-'.random_int(1, 90).' days'),
                'createdBy' => $admin,
            ]);

            if (PostStatus::PUBLISHED === $postData['status']) {
                PostCommentFactory::new()->withoutAutorefresh()->create([
                    'post' => $post,
                    'content' => 'Thanks for the update — great to see steady progress on the platform.',
                    'author' => $foo,
                    'createdBy' => $admin,
                ]);
            }
        }
    }
}
