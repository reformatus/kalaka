#!/usr/bin/env bash
# Runs on the IVK host over SSH, started by .github/workflows/deploy-ivk.yml.
# Arguments: the release's commit SHA, and 1 for a dry run.
# Output stays terse: the run log of a public repository is public.
set -euo pipefail

sha="$1"
dry_run="$2"

site="$HOME/domains/ifjusagepitok.com/public_html"
plugins="$site/wp-content/plugins"
php=/opt/alt/php83/usr/bin/php
wp() { "$php" /usr/local/bin/wp --path="$site" "$@"; }
deploy="$HOME/kalaka-deploy"
release="$deploy/releases/$sha"
previous="$deploy/previous"

[ "$(cat "$release/REVISION")" = "$sha" ] || { echo "The release does not match $sha."; exit 1; }

slugs=()
for dir in "$release"/plugins/*/; do
    slug="$(basename "$dir")"
    [ -f "$dir$slug.php" ] || { echo "$slug: main file missing."; exit 1; }
    "$php" -l "$dir$slug.php" > /dev/null || { echo "$slug: syntax error in the main file."; exit 1; }
    slugs+=("$slug")
done

for slug in "${slugs[@]}"; do
    if [ -d "$plugins/$slug" ]; then echo "$slug: update"; else echo "$slug: new (stays inactive)"; fi
done
echo "Live before: $(cat "$deploy/CURRENT" 2>/dev/null || echo none)"

if [ "$dry_run" = "1" ]; then
    echo "Dry run: the site was not changed."
    exit 0
fi

# Previous copies live outside wp-content/plugins, where WordPress would list them as plugins.
rm -rf "$previous"
mkdir -p "$previous"
for slug in "${slugs[@]}"; do
    if [ -d "$plugins/$slug" ]; then
        mv "$plugins/$slug" "$previous/$slug"
    fi
    mv "$release/plugins/$slug" "$plugins/$slug"
done
cat "$deploy/CURRENT" 2>/dev/null > "$previous/REVISION" || true
echo "$sha" > "$deploy/CURRENT"
echo "Switched to $sha."

# One wp-cli request boots the active plugins, so the schema upgrade runs here and a failure fails the run.
wp eval 'echo "Boot OK\n";'
wp litespeed-purge all --quiet || echo "LiteSpeed purge failed."
rm -rf "$site/wp-content/et-cache/"*
echo "Caches emptied."

code="$(curl -s -o /dev/null -w '%{http_code}' https://ifjusagepitok.com/)"
echo "Home page: HTTP $code"
[ "$code" = "200" ] || exit 1

# Keep the three newest releases.
find "$deploy/releases" -mindepth 1 -maxdepth 1 -type d -printf '%T@ %p\n' | sort -rn | tail -n +4 | cut -d' ' -f2- | xargs -r -d '\n' rm -rf
