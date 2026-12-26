# Production deployment

`deploy.sh` deploys the exact committed revision on `main`. As part of that
deployment, it brings PostgreSQL up to the schema version pinned by the same
revision **before** it publishes the application files.

## Database update behavior

The database update is version-driven; the script does not run every SQL file
that happens to be present in `docs/postgres/updates/`.

A schema release consists of all of the following committed files:

- `docs/postgres/VERSION`, containing the target positive integer version
- `docs/postgres/migration-chain.json`, containing every consecutive version
  through that target and the ordered, SHA-256-checksummed SQL updates for each
- `docs/postgres/SCHEMA.md`, whose leading `schema-version` marker matches the
  target version
- the SQL files referenced by the manifest under `docs/postgres/updates/`

During deployment, `deploy.sh` performs these steps:

1. It archives the committed revision into a temporary release directory.
2. It lints the release's PHP and validates the version pin, manifest, paths,
   and SQL checksums without accessing the database.
3. It runs the release's `db-version-minter.php` using
   `/etc/wowiekowie.com/api.env` for the database connection.
4. The minter takes a PostgreSQL advisory lock, reads the database's current
   version, and applies every missing version in manifest order in one
   transaction.
5. Each applied SQL file is recorded in `schema_migrations`. After every update
   succeeds, `database_schema_version` is advanced to the release pin and the
   transaction is committed.
6. Only after that commit does the deployment copy the application, migration,
   and schema-documentation files to `/var/www/wowiekowie.com`, followed by the
   HTTP health checks.

Re-running the same release is safe: updates already present in
`schema_migrations` are skipped, and an already-minted target version is left
at that version. Concurrent minters are serialized by the advisory lock.

If validation or a SQL update fails, the deployment exits before publishing
the new application files. SQL updates and the version-marker change are
rolled back together. PostgreSQL metadata tables may already have been created
by the minter, because their idempotent creation occurs before the update
transaction.

The process is forward-only. It refuses to deploy a release whose target is
older than the database, and it rejects a migration ledger that is inconsistent
with the committed chain. SQL updates must therefore be valid inside a
transaction; for example, do not use `CREATE INDEX CONCURRENTLY`.

Important boundaries:

- Merely adding a `.sql` file to `docs/postgres/updates/` does not schedule it.
  An unreferenced file is ignored; add it to a new manifest version and advance
  both version markers.
- Changing a referenced SQL file without updating its manifest checksum makes
  validation fail. Historical migrations should normally remain immutable.
- Once the database transaction commits, a later file-copy or health-check
  failure does not roll the database back. Migrations should remain compatible
  with the immediately preceding application release so that a deployment can
  be retried safely.

## Adding a schema version

1. Add one or more forward-only SQL files to `docs/postgres/updates/`.
2. Append the next consecutive version to
   `docs/postgres/migration-chain.json`, listing the SQL files in execution
   order with their lowercase SHA-256 digests.
3. Increase `docs/postgres/VERSION` and the leading `schema-version` marker in
   `docs/postgres/SCHEMA.md` to that same version, and update the schema history.
4. Validate the release before committing:

   ```bash
   php docs/postgres/db-version-minter.php --validate
   ```

The normal manual deployment, after pushing `main`, is:

```bash
./deploy/deploy.sh
```

The repository's `post-commit` hook also invokes the script on `main` with
`--allow-unpushed`. That flag skips only the `origin/main` equality check; the
branch and clean-worktree checks still apply.

To inspect a configured database separately from deployment, use:

```bash
php docs/postgres/db-version-minter.php --status
```

`--status` does not apply the migration chain, although it can idempotently
create the two migration metadata tables if they do not exist yet.

## Cartridge store

The translated game cartridges (about 560 MB of generated modules) are not in
the repository. They live in `/var/www/wowiekowie.com/cartridges/<game>/`,
beside the web root, and each `htdocs/games/<game>/cartridge` is a committed
link to that directory. The site, the tests and the deployment all read the
files through the link, at the same paths and URLs as before.

`deploy.sh` syncs `htdocs/` with `--delete` but never touches the store, so a
deployment cannot remove a cartridge. It stops before publishing if a link's
target is missing.

To add or replace a game's cartridge, build it into a scratch directory, then
install it into the store and commit the link:

```bash
sudo rsync --archive --delete --chown=root:www-data --chmod=D755,F644 \
    <built-cartridge-dir>/ /var/www/wowiekowie.com/cartridges/<game>/
ln -s /var/www/wowiekowie.com/cartridges/<game> htdocs/games/<game>/cartridge
```

A real `cartridge/` directory in the working tree is ignored by Git.

## Arcade checks before a main commit

With `core.hooksPath=.githooks`, commits to `main` that touch the arcade shell,
package manifests, or related checks verify a temporary archive of the staged
tree. This also runs when Posse prepares a squash. The hook installs the locked
Node dependencies in that archive and runs the package, history, guest and touch
checks followed by the Chromium layout and gameplay test. Install the Playwright
Chromium browser locally before merging arcade changes.

A failed check stops the commit before automatic deployment. For a change to a
pinned module, follow the package refresh and additive history steps in the
repository README. Stage the generated files with the code and rerun the check.

## Arcade sign-in

The site requires an active wowiekowie.com browser session for all arcade pages
and files under /games/. The overview, index.php and game.php stay public.
Nginx uses an internal FastCGI authorization subrequest before serving the
static files. Serving htdocs directly through a development file server skips
this check. Keep the local arcade preview server private.

Cookie-mode registration, login and refresh issue a separate HttpOnly, Secure
cookie scoped to /games/. Its signed identifier refers to the current refresh
row. PHP checks the account status and session expiry and revocation on every
request. The original refresh cookie remains scoped to /api/v1/auth.
The signaling protocol keeps its separate invitation credentials.

Deployment accepts the previous unmodified Nginx site file or the new one.
After PHP is installed, the first deployment installs the new site file,
checks the configuration, reloads Nginx and verifies anonymous module access
returns HTTP 403. Local configuration differences require review before rollout.

Run "bash tests/arcade-access.sh" as an unprivileged user on a development
machine with the site dependencies, Playwright Chromium, the local cartridge
store, PostgreSQL server tools, PHP 8.5 FPM, and Debian-style Nginx configuration
files. It starts isolated HTTPS, PHP and PostgreSQL processes and uses temporary
accounts. It never reloads the system Nginx service.
