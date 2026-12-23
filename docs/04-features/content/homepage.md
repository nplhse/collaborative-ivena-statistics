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

`page/home.html.twig` shows the content over the full width, centred, without breadcrumbs, card and sidebar. The page title is
the `h1` for screen readers; it is not visible. The blocks are the same as on other pages (`page/_blocks.html.twig`). Block
templates get the variable `homepage`, which the button block uses to leave out its dividing line.
