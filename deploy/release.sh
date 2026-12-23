#!/usr/bin/env bash
#
# Installs one release on the server and switches to it without downtime. CI runs this over SSH.
#
#   release.sh <release.tar.gz> <git sha>
#
# Layout under APP_ROOT (default /var/www/settle):
#   releases/<sha>/   one folder per release; the five newest are kept
#   shared/.env       the server's settings, never in Git
#   shared/storage/   logs and files that must outlive a release
#   current           link to the live release; nginx serves current/public
#
# Migrations run before the switch and are not undone by a rollback, so each migration must work
# with both the old and the new code (add a column first, use it in a later release).

set -euo pipefail

archive=$1
sha=$2
root=${APP_ROOT:-/var/www/settle}
fpm_service=${FPM_SERVICE:-php8.3-fpm}
health_url=${HEALTH_URL:-http://127.0.0.1/up}
release="$root/releases/$sha"

previous=""
if [ -L "$root/current" ]; then
    previous=$(readlink -f "$root/current")
fi

switch_to() {
    # Make the new link beside the old one, then rename it over the old one in a single step.
    ln -sfn "$1" "$root/current.next"
    mv -T "$root/current.next" "$root/current"
    sudo systemctl reload "$fpm_service"
    # Workers finish the job in hand, then start again on the code that is now live.
    php "$root/current/artisan" queue:restart
}

mkdir -p "$release" "$root"/shared/storage/{app,logs,framework/cache,framework/sessions,framework/views}
tar -xzf "$archive" -C "$release"
rm -f "$archive"

rm -rf "$release/storage"
ln -s "$root/shared/storage" "$release/storage"
ln -sfn "$root/shared/.env" "$release/.env"

php "$release/artisan" migrate --force
php "$release/artisan" optimize

switch_to "$release"

if ! curl -fsS --max-time 10 "$health_url" > /dev/null; then
    echo "Health check failed for $sha." >&2
    if [ -n "$previous" ] && [ "$previous" != "$release" ]; then
        switch_to "$previous"
        echo "Switched back to $(basename "$previous")." >&2
    fi
    exit 1
fi

# Keep the five newest releases.
find "$root/releases" -mindepth 1 -maxdepth 1 -type d -printf '%T@ %p\n' \
    | sort -rn | tail -n +6 | cut -d' ' -f2- | xargs -r rm -rf

echo "Release $sha is live."
