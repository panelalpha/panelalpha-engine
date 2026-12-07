# App recipes

The engine ships no app recipes. They live in the recipes repository,
[panelalpha/panelalpha-engine-recipes](https://github.com/panelalpha/panelalpha-engine-recipes)
(branch `master`), laid out as `<host>/<owner>/<repo>/panelalpha.yaml` with the
recipe's scripts and files beside it. New and changed recipes are merge requests
there.

An engine downloads that repository at install, at every engine update and once
a day (`pae recipes:update` runs it by hand) into core storage, under
`/var/www/html/storage/recipes/sets/<commit>/`. A failed download leaves the
recipes it has in use and is tried again the next day.

An operator's own recipes go in `/var/www/html/storage/recipes/local/<host>/<owner>/<repo>/`
inside core (the `core-storage` volume). They win over downloaded ones, and no
download or engine update writes there. A repository's own `.panelalpha/` wins
over both.

This folder stays as the engine's fallback tree and holds `_schema.json`, the
schema of `panelalpha.yaml` that the engine's tests hold its parser to; the
recipes repository carries the same file.

See [App recipes](../../../docs/07-supported-projects/app-recipes.md).
