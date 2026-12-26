#!/usr/bin/env bash

set -Eeuo pipefail

usage() {
    cat <<'EOF'
Usage: ./deploy/deploy.sh [--allow-unpushed]

Deploy the exact commit checked out on main. By default, deployment is allowed
only when the worktree is clean and HEAD matches origin/main. The versioned
post-commit hook uses --allow-unpushed after making the same branch/cleanliness
checks; manual deployments should use the default pushed-revision guard.
EOF
}

allow_unpushed=false
while (($# > 0)); do
    case "$1" in
        --allow-unpushed)
            allow_unpushed=true
            ;;
        -h|--help)
            usage
            exit 0
            ;;
        *)
            printf 'Unknown argument: %s\n' "$1" >&2
            usage >&2
            exit 2
            ;;
    esac
    shift
done

readonly SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
readonly REPO_ROOT="$(git -C "$SCRIPT_DIR/.." rev-parse --show-toplevel)"
readonly TARGET_BRANCH="main"
readonly REMOTE="origin"
readonly CURRENT_BRANCH="$(git -C "$REPO_ROOT" branch --show-current)"
readonly REVISION="$(git -C "$REPO_ROOT" rev-parse HEAD)"
readonly WEB_ROOT="/var/www/wowiekowie.com"
readonly API_ENV_FILE="/etc/wowiekowie.com/api.env"
readonly LOCK_FILE="/tmp/wowiekowie.com-deploy.lock"
readonly NPM="${WOWIE_NPM:-$(command -v npm)}"
readonly NODE="${WOWIE_NODE:-$(command -v node)}"

if [[ "$CURRENT_BRANCH" != "$TARGET_BRANCH" ]]; then
    printf 'Refusing to deploy branch %s; production deployments must come from %s.\n' \
        "${CURRENT_BRANCH:-detached HEAD}" "$TARGET_BRANCH" >&2
    exit 1
fi

if [[ -n "$(git -C "$REPO_ROOT" status --porcelain --untracked-files=normal)" ]]; then
    printf 'Refusing to deploy a dirty worktree. Commit or remove all changes first.\n' >&2
    exit 1
fi

if [[ "$allow_unpushed" == false ]]; then
    git -C "$REPO_ROOT" fetch --quiet "$REMOTE" "$TARGET_BRANCH"
    readonly REMOTE_REVISION="$(git -C "$REPO_ROOT" rev-parse "refs/remotes/$REMOTE/$TARGET_BRANCH")"
    if [[ "$REVISION" != "$REMOTE_REVISION" ]]; then
        printf 'Refusing to deploy %s: it does not match %s/%s at %s. Push main first.\n' \
            "${REVISION:0:12}" "$REMOTE" "$TARGET_BRANCH" "${REMOTE_REVISION:0:12}" >&2
        exit 1
    fi
fi

exec 9>"$LOCK_FILE"
if ! flock -n 9; then
    printf 'A wowiekowie.com deployment is already running.\n' >&2
    exit 1
fi

release_dir="$(mktemp -d /tmp/wowiekowie.com-release.XXXXXX)"
cleanup() {
    rm -rf -- "$release_dir"
}
trap cleanup EXIT

printf 'Deploying wowiekowie.com at %s\n' "${REVISION:0:12}"

# The NES checks authenticate retained release receipts and maintenance sources.
# Validate the complete committed tree before installing the public directories.
git -C "$REPO_ROOT" archive "$REVISION" | tar -x -C "$release_dir"
printf '%s\n' "$REVISION" >"$release_dir/htdocs/.deployment-revision"

while IFS= read -r -d '' php_file; do
    php -l "$php_file" >/dev/null
done < <(find "$release_dir/htdocs" "$release_dir/api" "$release_dir/includes" "$release_dir/database" "$release_dir/docs" -type f -name '*.php' -print0)

php "$release_dir/docs/postgres/db-version-minter.php" --validate
"$NPM" --prefix "$release_dir" ci --no-audit --no-fund
"$NPM" --prefix "$release_dir" run typecheck
"$NPM" --prefix "$release_dir" run test:arcade
"$NODE" "$release_dir/maintenance/nes-capability-audit.mjs" "$release_dir"
"$NODE" "$release_dir/tests/collectibles-inventory.test.mjs"
php "$release_dir/tests/public-ux-accessibility.php"
php "$release_dir/tests/public-page-security.php"
php "$release_dir/tests/deployment-revision.php"

# Each game's cartridge/ is a link into the cartridge store, which lives beside
# the web root so the htdocs sync below never deletes it. A link whose target is
# missing would publish a game that cannot load.
while IFS= read -r -d '' cartridge_link; do
    if [[ ! -r "$cartridge_link/cartridge-manifest.json" ]]; then
        printf 'Cartridge store is missing %s (expected at %s).\n' \
            "${cartridge_link#"$release_dir/"}" "$(readlink "$cartridge_link")" >&2
        exit 1
    fi
done < <(find "$release_dir/htdocs/games" -mindepth 2 -maxdepth 2 -name cartridge -type l -print0)

# Cache-bust stylesheets by content so CSS edits never need a manual ?v= bump.
"$NODE" "$release_dir/deploy/stamp-assets.mjs" "$release_dir/htdocs"

if ! sudo -n test -r "$API_ENV_FILE"; then
    printf 'Missing readable API environment file: %s\n' "$API_ENV_FILE" >&2
    exit 1
fi

# The arcade is served directly by nginx. Only migrate the exact pre-gate
# site configuration, leaving unrelated local configuration changes intact.
site=/etc/nginx/sites-available/wowiekowie.com.conf
new_site="$release_dir/deploy/nginx/wowiekowie.com.conf"
old_site="$release_dir/maintenance/snes-site-originals/20261226185316641/deploy/nginx/wowiekowie.com.conf.snapshot"
if [[ ! "$site" -ef /etc/nginx/sites-enabled/wowiekowie.com.conf ]] ||
    ! { cmp -s "$new_site" "$site" || cmp -s "$old_site" "$site"; }; then
    printf 'Review the installed wowiekowie.com nginx configuration before enabling the arcade gate.\n' >&2
    exit 1
fi

sudo -n install -d -o root -g www-data -m 0755 \
    "$WEB_ROOT/htdocs" "$WEB_ROOT/api" "$WEB_ROOT/includes" "$WEB_ROOT/database" "$WEB_ROOT/docs"

sudo -n env WOWIE_ENV_FILE="$API_ENV_FILE" \
    php "$release_dir/docs/postgres/db-version-minter.php"
sudo -n env WOWIE_ENV_FILE="$API_ENV_FILE" \
    php "$release_dir/database/seed-trivia.php"
# The PoE 2 planner loads its passive tree from the API, so the pinned export
# must be imported before the code that requests it is published.
sudo -n env WOWIE_ENV_FILE="$API_ENV_FILE" \
    php "$release_dir/database/seed-poe2-tree.php"
# The shared collectibles lock keeps this catalog sync and the scheduled store
# refresher (wowiekowie-collectibles-refresh.timer) from ever overlapping.
sudo -n flock -w 1800 /run/lock/wowiekowie-collectibles.lock env WOWIE_ENV_FILE="$API_ENV_FILE" \
    php "$release_dir/database/sync-collectibles.php" --catalog-only

# Publish the code and the release's version document only after every database
# update and the database version marker have committed successfully.
sudo -n rsync --archive --delete --delay-updates \
    --chown=root:www-data --chmod=D755,F644 \
    "$release_dir/includes/" "$WEB_ROOT/includes/"

sudo -n rsync --archive --delete --delay-updates \
    --chown=root:www-data --chmod=D755,F644 \
    "$release_dir/database/" "$WEB_ROOT/database/"

sudo -n rsync --archive --delete --delay-updates \
    --chown=root:www-data --chmod=D755,F644 \
    "$release_dir/docs/" "$WEB_ROOT/docs/"

sudo -n rsync --archive --delete --delay-updates \
    --chown=root:www-data --chmod=D755,F644 \
    "$release_dir/htdocs/" "$WEB_ROOT/htdocs/"

sudo -n rsync --archive --delete --delay-updates \
    --chown=root:www-data --chmod=D755,F644 \
    "$release_dir/api/" "$WEB_ROOT/api/"

# Install once, after PHP can handle the internal auth request. No other
# virtual host is replaced. Restore the old file if nginx rejects the change.
if ! cmp -s "$new_site" "$site"; then
    cmp -s "$old_site" "$site" || exit 1
    sudo -n install -o root -g root -m 0644 "$new_site" "$site"
    if ! sudo -n nginx -t || ! sudo -n systemctl reload nginx; then
        sudo -n install -o root -g root -m 0644 "$old_site" "$site"
        exit 1
    fi
fi

# New nginx workers can take a moment to start accepting connections.
for _ in {1..10}; do
    status="$(curl --noproxy '*' --silent --show-error --output /dev/null --write-out '%{http_code}' \
        --resolve wowiekowie.com:443:127.0.0.1 https://wowiekowie.com/games/arcade/ui.mjs)"
    if [[ "$status" == 403 ]]; then break; fi
    sleep 1
done
if [[ "$status" != 403 ]]; then
    printf 'Arcade access check failed. Expected HTTP 403 for anonymous module access, received %s.\n' "$status" >&2
    exit 1
fi

curl --noproxy '*' --fail --silent --show-error \
    --resolve wowiekowie.com:443:127.0.0.1 \
    https://wowiekowie.com/ >/dev/null

curl --noproxy '*' --fail --silent --show-error \
    --resolve wowiekowie.com:443:127.0.0.1 \
    https://wowiekowie.com/health \
    | php -r '$payload = json_decode(stream_get_contents(STDIN), true); exit(is_array($payload) && ($payload["status"] ?? null) === "ok" && ($payload["revision"] ?? null) === $argv[1] ? 0 : 1);' "$REVISION"

curl --noproxy '*' --fail --silent --show-error \
    --resolve wowiekowie.com:443:127.0.0.1 \
    https://wowiekowie.com/api/games >/dev/null

curl --noproxy '*' --fail --silent --show-error \
    --resolve api.wowiekowie.com:443:127.0.0.1 \
    https://api.wowiekowie.com/health \
    | php -r '$payload = json_decode(stream_get_contents(STDIN), true); exit(is_array($payload) && ($payload["status"] ?? null) === "ok" && ($payload["database"] ?? null) === "ok" && ($payload["revision"] ?? null) === $argv[1] ? 0 : 1);' "$REVISION"

printf 'Deployment complete: %s\n' "${REVISION:0:12}"
