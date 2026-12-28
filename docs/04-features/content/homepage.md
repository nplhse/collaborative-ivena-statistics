# Homepage

**Audience:** Developers and administrators who change the public start page (`/` for guests).

The homepage is an editorial page with the page key `home` (#433). Its content is edited like that of every other page
([page-translations.md](page-translations.md)). A page key is unique, so there is at most one homepage.

A new installation has no homepage until an administrator creates and publishes one. The demo data contains one.

## Rules

`Page::validateHomepage()` checks them when the page is saved:

- The visibility is `public`.
- The homepage has no parent page and no subpages.

## Addresses

| Request | Homepage published | No homepage |
|---|---|---|
| `/` as a guest | homepage | redirect (302) to `/login` |
| `/` signed in | dashboard | dashboard |
| own path (for example `/home`) as an administrator | homepage | 404 |
| own path as anyone else | 404 | 404 |

`/` is the only public address, in every language. The own path comes from the slug that every translation needs. It lets
administrators check the page, because they see the dashboard at `/`. It shows the translation of that path and does not
redirect to the language of the request.

The language at `/` follows the same rule as other pages: the request locale, else the default locale of the content. If neither
has a published translation, the page counts as not published.

The homepage does not appear in the page navigation, on the sitemap page or with its own path in `sitemap.xml`, which lists `/`.

## Caching

`HomepageRenderer` caches the rendered content for guests per language in the pool `cache.content.homepage`, with the title and the
description. A request that finds it there needs no query for the content and the key figures. "No homepage published" is
cached too.

- Saving, publishing, withdrawing or deleting any page clears the cache (`HomepageCacheInvalidationListener`). Every page counts, because
  blocks can show titles of other pages. An autosaved draft does not clear it.
- The content is rendered again after one hour at the latest. The key figures and the board members can be that old. The number of
  allocations comes from a cache of its own and can be up to two hours old.
- The weekly job for the statistics on pages clears the cache, so new numbers show at once
  ([Statistics on pages](page-translations.md#statistics-on-pages)).
- The version of the application is part of the cache key, so a release does not show content of the old templates.
- Changes that do not go through Doctrine, for example a restored backup, need
  `php bin/console cache:pool:clear cache.content.homepage` or show after one hour.
- Administrators see the homepage at its own path without the cache.

The page around the content (navigation, footer, cookie notice, feedback form) is not cached. It depends on the visitor.
Block templates on the homepage must not depend on the visitor either, because all guests share the cached content.

In the development environment, the cache lives for one request only.

## Layout

`page/_home_content.html.twig` shows the content without breadcrumbs, card and sidebar, as horizontal bands (`PageContentBands`):

- A full-width block (`PageContentBlockType::isFullWidth()`: hero, key figures, features and statistic) is a band of its own.
- Other neighbouring blocks with the same background share a narrow, centred band.

Every block of the homepage has the option "Grey background" in the editor (`shaded` next to `enabled` in the stored block).
Without it, the background is white. Neighbouring areas with the same background look like one area, and a thin line marks
every change between white and grey. Disabled blocks do not count. Other pages do not offer the option, because their blocks
stand in a card.

A block without output, for example a statistic that must not be shown, leaves no band and no line.

All blocks can also be used on other pages. Block templates get the variable `homepage`, for example to leave out the
dividing line of the button block or to show the hero in its large form.

The title of the first hero is the `h1`. Without a hero, the page title is the `h1` for screen readers; it is not visible.
