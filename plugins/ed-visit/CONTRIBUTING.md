# Contributing

The ED visit plugin follows the contribution rules of the application Collaborative IVENA Statistics: see its
[CONTRIBUTING.md](../../CONTRIBUTING.md) (pull requests, Conventional Commits, English, checks before a pull request,
tests with the code). The plugin adds these rules:

-   The plugin uses only the [plugin API](../../docs/02-architecture/plugin-api.md) of the application. A change that
    needs more starts with a new hook in the application.
-   Texts go into the translation domain `EdVisit`, EN and DE together.
-   Migrations of the plugin's own tables go into `migrations/` (namespace `Cois\Plugin\EdVisit\Migrations`) and are
    generated only with the plugin installed in the application.
-   Before a pull request run `make check` and `make test` in the plugin folder, see [AGENTS.md](AGENTS.md#checks).
-   Add a line for your change to the section "Unreleased" of [CHANGELOG.md](CHANGELOG.md).
