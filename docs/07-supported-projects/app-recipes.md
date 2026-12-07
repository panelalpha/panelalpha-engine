# App recipes

A recipe tells the engine how to run one known application: which stack, which commands, which database, how to log in. It is a `panelalpha.yaml` with optional scripts and files beside it, shaped like the `.panelalpha/` folder a repository can carry itself ([panelalpha.yaml](panelalpha-yaml.md)), and filed under the address the application is cloned from: `<host>/<owner>/<repo>/`, for example `github.com/n8n-io/n8n/`.

## Where the engine finds one

For a project cloned from a repository the engine takes the first of these that has something for it, and takes it whole; it never mixes files from two of them:

1. **The repository's own** `.panelalpha/`, `panelalpha.md` or `panelalpha.yaml`. An upstream that describes its own hosting knows more than anyone writing about it from outside, so nothing below ever replaces it.
2. **Your own recipes** on this server, in `recipes/local/` of the engine's storage. Nothing the engine downloads or updates writes there.
3. **The downloaded recipes** from the [recipes repository](https://github.com/panelalpha/panelalpha-engine-recipes).

The engine itself ships no recipes. A repository none of these has a recipe for is deployed by what the engine detects in its files: [How detection works](how-detection-works.md).

## The downloaded recipes

New and fixed recipes are published in the recipes repository, [panelalpha/panelalpha-engine-recipes](https://github.com/panelalpha/panelalpha-engine-recipes), branch `master`, and reach every engine without an engine update. Its layout is the one this page describes, at the top of the repository: `github.com/<owner>/<repo>/panelalpha.yaml`, `codeberg.org/…` and so on.

The engine downloads it:

- when it is installed and at every engine update;
- once a day, at a minute of the hour of its own, so engines do not all ask at once;
- when you run `pae recipes:update`.

The download is an anonymous HTTPS Git download of the branch's newest commit, nothing else: no token, no GitHub API. When the branch has not moved since the last check, nothing is downloaded.

Before the engine switches to a downloaded set it reads every recipe in it the way a deploy would. A recipe it cannot read is left out; if the set in use had a working copy of it, that copy is kept. A download that is no recipe set at all (empty, another layout, or a link pointing outside it) is refused whole. Either way the set in use stays until a good one replaces it.

**Offline, or when the download fails**, the engine keeps the set it has and tries again the next day. An engine that never downloaded one has only your own recipes, and deploys every other repository by what it detects in its files. A failed download never fails an install, an update or a deploy. A source that does not answer is given up on after 15 seconds, and `pae recipes:update` and `pae recipes:status` say in one sentence what failed: the name did not resolve, the host did not answer or refused, or the repository was not found or is private.

The engine keeps the set in use and the one before it in its storage, under `recipes/sets/<commit>/`, and switches between them in one step: a deploy reads either the old set or the new one, never half of each.

### Turning it off, or using another source

| Setting | `.env-core` | Default |
|---|---|---|
| Download | `RECIPES_DOWNLOAD` | on |
| Repository | `RECIPES_SOURCE` | `https://github.com/panelalpha/panelalpha-engine-recipes` |
| Branch | `RECIPES_BRANCH` | `master` |

Change them with `pae configure recipes` or `PUT /api/system/recipes`; both store them in the engine database, where they win over `.env-core`. Turned off, the downloaded recipes stop being used at once; your own remain. Another repository must be an `http` or `https` Git address that can be read without a login, laid out like the recipes repository.

### Checking what is in use

`pae recipes:status`, `GET /api/system/recipes` and the `recipes` block of `GET /api/system/info` show the source, the commit in use, when it was last checked and how that went, and how many recipes are downloaded, left out and your own.

## Writing your own recipe

To deploy a repository you do not control in a way of your own, write the recipe on the server instead of in the repository. It wins over the downloaded one for that repository, and no download or engine update touches it.

Inside the engine's core container the folder is `/var/www/html/storage/recipes/local/`. From the engine's directory on the host:

```bash
cd /opt/panelalpha/shared-hosting
docker compose exec core mkdir -p /var/www/html/storage/recipes/local/github.com/acme/app
docker compose cp panelalpha.yaml core:/var/www/html/storage/recipes/local/github.com/acme/app/panelalpha.yaml
docker compose exec core chown -R www-data:www-data /var/www/html/storage/recipes/local
```

The folder holds what a recipe in the recipes repository holds:

```text
github.com/acme/app/
  panelalpha.yaml                        required: the keys of panelalpha.yaml
  hooks/precheck.sh                      before the clone
  hooks/prepare.sh                       after the clone, before the build
  overrides/entrypoint.sh                replaces the generated entrypoint
  overrides/app.sh                       user management and sign-in
  overrides/docker-compose.yml           replaces the project's compose file
  overrides/docker-compose.override.yml  layers over it
  files/<path>                           copied into the project at <path>
  checks/                                the recipe's own health checks
```

Use no symbolic links inside it. The next deploy of a project cloned from that repository uses it; no restart is needed. A recipe of your own that cannot be read fails that deploy with a message naming it, rather than being passed over, so a typo does not go unnoticed. Remove the folder to go back to the downloaded recipe.

To share a recipe with everyone, open a merge request in the recipes repository instead: that is where new and changed recipes go.
