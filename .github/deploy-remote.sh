#!/usr/bin/env bash
# Runs on the Hostinger host over SSH, started by .github/workflows/deploy.yml.
# Arguments: the site (ivk or refisz), the release's commit SHA, and 1 for a dry run.
# Output stays terse: the run log of a public repository is public.
set -euo pipefail

site_id="$1"
sha="$2"
dry_run="$3"

case "$site_id" in
    ivk) domain=ifjusagepitok.com ;;
    refisz) domain=refisz.hu ;;
    *) echo "Unknown site: $site_id"; exit 1 ;;
esac
url="https://$domain"
site="$HOME/domains/$domain/public_html"
plugins="$site/wp-content/plugins"
php=/opt/alt/php83/usr/bin/php
wp() { "$php" /usr/local/bin/wp --path="$site" "$@"; }
# Each site keeps its own releases, live revision and previous copies: both sites share one home folder.
deploy="$HOME/kalaka-deploy/$site_id"
release="$deploy/releases/$sha"
live_before="$(cat "$deploy/CURRENT" 2>/dev/null || echo initial)"
# The folders this run replaces, kept per replaced revision so a retry never overwrites a good copy.
previous="$deploy/previous/$live_before"
phase=check

# Keeps the three newest entries of a folder.
prune() {
    [ -d "$1" ] || return 0
    find "$1" -mindepth 1 -maxdepth 1 -type d -printf '%T@ %p\n' | sort -rn | tail -n +4 | cut -d' ' -f2- \
        | xargs -r -d '\n' rm -rf
}

on_exit() {
    local status=$?
    if [ "$status" -ne 0 ]; then
        case "$phase" in
            switching)
                echo "FAILED while switching: the site may be half-switched (some plugins new, some old)."
                echo "Roll back by hand: move the folders from ~/kalaka-deploy/$site_id/previous/$live_before/ back into wp-content/plugins/." ;;
            switched)
                echo "FAILED after the switch: the new code is live."
                echo "Roll back by hand if needed: move the folders from ~/kalaka-deploy/$site_id/previous/$live_before/ back into wp-content/plugins/. A schema upgrade the new code ran is not undone by that." ;;
            *)
                echo "FAILED before the switch: the site was not changed." ;;
        esac
    fi
    prune "$deploy/releases"
}
trap on_exit EXIT

[ "$(cat "$release/REVISION")" = "$sha" ] || { echo "The release does not match $sha."; exit 1; }

# The checks below run on the command-line PHP, which may differ from the site's own PHP version (set per
# site in hPanel). Kaláka needs 8.3, so the site's version is read from a page no cache serves.
web_php="$(curl -sI "$url/wp-login.php" | tr -d '\r' | sed -n 's/^[Xx]-[Pp]owered-[Bb]y: PHP\/\([0-9]*\.[0-9]*\).*/\1/p' | head -n 1)"
echo "Site PHP: ${web_php:-unknown}"
case "$web_php" in
    8.[3-9]|9.*) ;;
    *) echo "The site does not run PHP 8.3 or later (or its version cannot be read): switch it in hPanel first."; exit 1 ;;
esac

slugs=()
for dir in "$release"/plugins/*/; do
    slug="$(basename "$dir")"
    [ -f "$dir$slug.php" ] || { echo "$slug: main file missing."; exit 1; }
    "$php" -l "$dir$slug.php" > /dev/null || { echo "$slug: syntax error in the main file."; exit 1; }
    slugs+=("$slug")
done

echo "Live before: $live_before"
if [ "$live_before" = "$sha" ]; then
    echo "$sha is already live: no switch."
else
    for slug in "${slugs[@]}"; do
        if [ -d "$plugins/$slug" ]; then echo "$slug: update"; else echo "$slug: new (stays inactive)"; fi
    done
fi

if [ "$dry_run" = "1" ]; then
    echo "Dry run: the site was not changed."
    exit 0
fi

if [ "$live_before" != "$sha" ]; then
    # Previous copies live outside wp-content/plugins, where WordPress would list them as plugins.
    mkdir -p "$previous"
    phase=switching
    for slug in "${slugs[@]}"; do
        if [ -d "$plugins/$slug" ]; then
            if [ -d "$previous/$slug" ]; then
                # A failed run already kept the good copy; what is live now is that run's new code.
                rm -rf "${plugins:?}/$slug"
            else
                mv "$plugins/$slug" "$previous/$slug"
            fi
        fi
        mv "$release/plugins/$slug" "$plugins/$slug"
    done
    echo "$sha" > "$deploy/CURRENT"
    phase=switched
    echo "Switched to $sha."
    prune "$deploy/previous"
fi
phase=switched

# One wp-cli request boots the active plugins and runs the schema upgrade. Kaláka's boot catches a
# module's failure and closes the site instead of failing the request, so the outcome is read back.
# shellcheck disable=SC2016 # PHP code, not shell.
wp eval '
if (!class_exists("\\Kalaka\\Foundation\\Api\\LoadState")) {
    echo "Kaláka is not active: no boot check.\n";
    return;
}
$state = \Kalaka\Foundation\Api\LoadState::current();
if ($state->isOpen()) {
    echo "Kaláka booted: every module loaded.\n";
    return;
}
foreach ($state->failures as $failure) {
    echo "Load failure in module: " . $failure->moduleId . "\n";
}
WP_CLI::halt(1);
'
wp litespeed-purge all --quiet || echo "LiteSpeed purge failed."
rm -rf "$site/wp-content/et-cache/"*
echo "Caches emptied."

code="$(curl -s -o /dev/null -w '%{http_code}' "$url/")"
echo "Home page: HTTP $code"
[ "$code" = "200" ]
