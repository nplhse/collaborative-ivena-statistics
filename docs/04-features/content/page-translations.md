# Page translations (CMS)

Multilingual static pages in the Content bounded context. Architecture decision: [ADR 013](../../02-architecture/decisions/013-page-multilingual-content.md).

## Model

- **Page** — shared identity, hierarchy, `PageKey`, visibility, sort order
- **PageTranslation** — locale-specific `title`, `slug`, `path`, `content` (block JSON), publication `status`
  and an optional short description `summary` (one sentence, at most 300 characters, #1578)

URLs remain `/{path}` (no locale prefix). Paths are unique across all locales.

## Configuration

| Setting | Default | Notes |
|---|---|---|
| `APP_CONTENT_DEFAULT_LOCALE` / `app.content.default_locale` | `en` | Language of a page shown when it has no published translation in the visitor's language. Set `de` where pages are written in German first. |

Independent of the interface language (Symfony `default_locale`), which exists in full in English and German.

## Admin

1. Create/edit structural **Page** (parent, key, visibility, sort order)
2. Open page detail → manage **translations** per locale (edit or add)
3. Edit content in **Page translation** CRUD (reuses the existing block editor)
4. On translation **detail**, use the relations panel for links to the parent page and sibling locales (edit / create missing)

## Short description

The short description (`summary`) is edited with the title, outside the draft. It is shown on the subpage cards and the
help topic cards, in the help search instead of the text excerpt, and as the page's `<meta name="description">`.
Subpage cards also show an estimated reading time, from the words of the saved content at 200 words per minute
(`PageTranslation::getReadingMinutes()`).

## Blocks

| Block | Content |
|---|---|
| Rich text, image, call to action, quote, headline, highlight, accordion | editorial content |
| Cards (`cards`, #1578) | one to four cards, each with an optional icon from the content icon list, title, short rich text and an optional link (a path on this site, an anchor or an http(s) address; label defaults to "Read more") |
| Subpages (`child_pages`, #1578) | cards for the visible subpages of the page with title, short description and reading time; optionally numbered as steps |
| Learn more (`read_more`, #1590) | an optional heading (default "Learn more") and one to eight curated links, usually at the end of the content. A link to a page on this site shows the page title and short description in the shown language unless a link text is given; any other address, and a page the viewer cannot see, is shown only with a link text |
| Board members (`board_members`) | no settings; cards for all enabled users who hold `ROLE_BOARD_MEMBER` themselves (admins are not included through the role hierarchy), sorted by display name or username. Participants see the display name (username as fallback), the user's hospitals and a link to the profile. Everyone else sees the display name with its initials, or "Board Member" without one, and never the username, unlike the display name rule of #462 elsewhere: the block lists the board's accounts, so it must not reveal their sign-in names (#1711) |
| Hero (`hero`, #433) | a title, an optional subtitle and up to two buttons, each with a label and an address (a path on this site, an anchor, an http(s) address or `mailto:`). The main button is highlighted and stands on the right |
| Key figures (`key_figures`, #433) | one to four of the platform numbers allocations, participating hospitals, users and imports, in the chosen order. The numbers are the same as on the dashboard and are visible to everyone who can see the page |
| Features (`features`, #433) | an optional heading and subtitle, up to eight entries and up to eight images, at least one of either. An entry has an optional icon, a title, plain text and an optional link; the entries form a centred grid or a list with the icon on the left. Images come from the media library, stand right or left of the entries and below them on small screens. One image stands alone, several form a slider; both open in the lightbox |
| Statistic (`statistic`, #1801) | a heading, an optional text and a public view saved in the analysis explorer, see [Statistics on pages](#statistics-on-pages) |
| Plugins (`plugins`) | one to twelve plugins as a list, each with a name, a short plain text, the http(s) address of its repository, an optional Composer package and an optional icon from the content icon list (default: a puzzle piece). With a package, the page shows `composer require <package>` with a copy button. See [Plugins on pages](#plugins-on-pages) |
| Help search, help topics | see [help.md](help.md) |

Editors choose card icons, the custom icon of a highlight block and the icon of a page or help article from a list
of content icons (`ContentIconCatalog`, #2569): a select grouped by category, with a preview of the chosen icon next
to it. A stored icon outside the list stays the selected value until an editor picks another one. The admin checks
icons against the icon set when saving, because an unknown icon would fail when the page is shown.
`bin/console app:content:check-icons` lists stored icons that are not installed or not in the list; it changes
nothing. Rich text in cards and accordion items passes the same sanitizer as rich-text blocks.

Image and features blocks store the address of an image when the page is saved. After replacing the file of a media item,
save the pages that use it again. Visitors see an image only if the media item is public.

### Statistics on pages

The statistics block (#1801) shows a public explorer view as a guest may see it
([ADR 060](../../02-architecture/decisions/060-saved-explorer-views-on-public-pages.md)). The rules for the numbers are in
[analysis-explorer.md](../statistics/analysis-explorer.md#saved-views-on-public-pages-1801).

- **Choice:** the editor offers all allowed public views as "title (username)", own views first. The title of the view does
  not appear on the page, because its creator can change it. The heading of the block is therefore required.
- **The page follows the view.** A changed view changes the chart. On the homepage this can take up to one hour. When the view
  is deleted, made private or no longer allowed, guests see nothing in its place. Administrators see the reason. In the
  editor, the field of such a block is empty, and the page can be saved again after another view was chosen or the block was
  removed.
- **Warning in the explorer:** the creator of a view is warned before deleting it, making it private or saving a changed
  analysis when a page uses it. The warning names the pages the creator can open. Other pages, for example drafts, are only
  counted. Administrators see all titles. Disabled blocks do not count.
- **Below the chart:** the date of the computation, the values as a table, and for the whole period a note that the number of
  hospitals changes and the current year is incomplete. When some values are hidden to protect hospitals, a note says that a
  gap in the chart does not mean zero (#3282). Participants get a link to the view in the explorer, except on the homepage.
- **Weekly job:** `RefreshPageStatisticsMessage` runs on Saturdays at 05:15 (Europe/Berlin). It computes the views in enabled
  statistics blocks of all published pages again, in every language, and clears the cached homepage. When a computation fails,
  the old result stays, and the run fails after the other views are done. Between two runs, only a view without a stored result
  is computed, when the page is opened.

## Plugins on pages

The list is maintained by hand and does not show which plugins are installed. In the editor, the button "Get info from
GitHub" reads a public repository once (`GitHubRepositoryClient`, no key needed):

- An empty name, description and package are filled in. Texts of the editor stay. The package is only taken over when it
  exists on Packagist, because `composer require` would fail otherwise.
- Topics, license and the newest release (pre-releases included) always come from GitHub. The editor shows them but cannot
  change them. Another click updates them, another address clears them.
- The values are stored in the block when the page is saved, with the date of the request. The page shows this date and
  never sends a request to GitHub. Each translation has its own values.

The button works for addresses on github.com. GitHub allows 60 requests per hour and IP without a key, and one click needs
three. When `GITHUB_TOKEN` is set, the request sends it. Private repositories are refused in any case.

## Block editor

Content blocks are edited in the translation form (`PageContentBlockType`, Stimulus controller
`page-block-editor`).

- Changing a block's type swaps its fields at once. Fields that keep their meaning are carried over: only the
  rich-text body (`html`) between rich text and highlight. Fields that merely share a name, such as the `text`
  of a quote and of a headline, are not.
- If the change would discard content (`PageContentBlockType::contentFields()`), the editor asks first;
  cancelling keeps the old type. Presentation settings (level, alignment, size, …) fall back to defaults.
- The server applies the same rules (`PageContentBlockTypeChange`): when fields of the old type with content
  arrive together with a new type (for example without JavaScript), the type change is refused and reported at
  the block, and the content stays.
- Invalid blocks are reported at the block; the input is kept.
- Moving a block (arrow buttons, `collection-reorder` controller) only moves it on the page and updates its hidden
  `position` field. Field names keep the key the block had when the page was loaded, so nested accordion items and
  rich-text editors stay with their block. The server stores the blocks in position order
  (`PageContentBlockOrder`), numbers validation messages by that order, and after a failed save the editor
  restores the order from the submitted positions. Keyboard focus stays on the moved block and a screen reader
  announcement reports the new position.

### Drafts and autosave

Decision: [ADR 036](../../02-architecture/decisions/036-page-editor-draft-copy.md).

- On a saved translation the editor saves the content blocks as a draft (`draft_content`) about two seconds
  after the last change. A status line under the page header shows "unsaved", "saving", "saved" or "failed"
  (with retry). Leaving the page with unsaved changes asks for confirmation.
- The draft may be incomplete and is never shown publicly. "Save changes" validates it and writes it into
  `content`; for a published translation that is the moment the change goes live.
- When a draft exists, the editor opens it and offers "discard draft", which returns to the saved version.
- Autosave, explicit save and discard carry the draft revision they are based on; the server refuses older ones,
  so a late autosave or a second tab cannot overwrite newer input or bring back a discarded draft. On a
  conflict the editor asks to reload.
- Title, slug, status and the table-of-contents switch are not part of the draft.
- The editor has one "Language XX" action per other locale: it opens that translation's editor (with its own
  draft) or, when the translation is missing, the form to create it. This action and "Back to page" save
  pending changes as a draft before they leave; if that fails, the editor stays open and shows the error.
- The page detail marks translations that have a draft ("Unsaved draft").

## Frontend language switch

The existing navbar locale switcher uses page sibling targets when present: switching locale goes through `app_locale_switch` and redirects to the published sibling translation’s path (paths stay globally unique, no `/{locale}` prefix). If no sibling exists for the target locale, the switcher keeps the current URL.

## Opening a page via the path of another locale

A page view renders the translation identified by the path ([ADR 013](../../02-architecture/decisions/013-page-multilingual-content.md), point 8). The page navigation and the rest of the UI use the request locale (user setting, locale cookie or `Accept-Language`). To keep both in one language, `PageController` compares them:

| Path translation | Published, viewable sibling in the request locale | Result |
|---|---|---|
| request locale | – | page is shown |
| other locale | yes | `302 Found` to the sibling's path, query string kept |
| other locale | no | requested translation is shown; request locale is not changed |

The redirect is temporary on purpose: its target depends on the visitor's locale, and the requested URL stays a valid address of its own translation. The target translation has the request locale, so it is shown without a further redirect. Switching the language with the locale switcher sets the new locale before it redirects to the sibling path, so it does not trigger this redirect.
