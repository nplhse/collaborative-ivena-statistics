# Homepage

**Audience:** Developers and administrators who change the public start page (`/` for guests).

The homepage is an editorial page with the page key `home` (#433). Its content is edited like that of every other page
([page-translations.md](page-translations.md)). A page key is unique, so there is at most one homepage.

## Rules

`Page::validateHomepage()` checks them when the page is saved:

- The visibility is `public`.
- The homepage has no parent page and no subpages.

## Addresses

| Request | Homepage published | No homepage |
|---|---|---|
| `/` as a guest | homepage | static template `@Content/public/home.html.twig` |
| `/` signed in | dashboard | dashboard |
| own path (for example `/home`) as an administrator | homepage with the edit button | 404 |
| own path as anyone else | 404 | 404 |

`/` is the only public address, in every language. The own path comes from the slug that every translation needs. It lets
administrators check the page, because they see the dashboard at `/`. It shows the translation of that path and does not
redirect to the language of the request.

The language at `/` follows the same rule as other pages: the request locale, else the default locale of the content. If neither
has a published translation, the page counts as not published.

The homepage does not appear in the page navigation, on the sitemap page or with its own path in `sitemap.xml`, which lists `/`.

## Layout

`page/home.html.twig` shows the content without breadcrumbs, card and sidebar, as horizontal bands (`PageContentBands`):

- A full-width block (`PageContentBlockType::isFullWidth()`: hero, key figures and features) is a band of its own.
- Other neighbouring blocks with the same background share a narrow, centred band.

Every block of the homepage has the option "Grey background" in the editor (`shaded` next to `enabled` in the stored block).
Without it, the background is white. Neighbouring areas with the same background look like one area, and a thin line marks
every change between white and grey. Disabled blocks do not count. Other pages do not offer the option, because their blocks
stand in a card.

All blocks can also be used on other pages. Block templates get the variable `homepage`, for example to leave out the
dividing line of the button block or to show the hero in its large form.

The title of the first hero is the `h1`. Without a hero, the page title is the `h1` for screen readers; it is not visible.
