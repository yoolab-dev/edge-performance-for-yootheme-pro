#!/usr/bin/env bash
# Builds installable packages into dist/: edgeperf-wordpress-<version>.zip and
# edgeperf-joomla-<version>.zip. Replaces the Starter Plugin's Taskfile (no go-task needed).
#
# Usage: bin/build.sh [wordpress|joomla|all] [version]   (default: all, 0.0.0-dev)
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
target="${1:-all}"
version="${2:-0.0.0-dev}"
# zip stores local time: pin the zone so every machine writes the same bytes.
export TZ=UTC
# File times come from the last commit (SOURCE_DATE_EPOCH convention): the same commit gives the
# same bytes, and each release gets new times, so PHP's opcache (which compares mtimes) never keeps
# running the previous version after an update. A tree with uncommitted changes uses "now".
if epoch="$(git -C "$root" log -1 --format=%ct 2>/dev/null)" && [[ -z "$(git -C "$root" status --porcelain 2>/dev/null)" ]]; then
    :
else
    epoch="$(date -u +%s)"
fi
epoch="${SOURCE_DATE_EPOCH:-$epoch}"
date="$(date -u -d "@$epoch" +%Y-%m-%d)"
dist="$root/dist"

if [[ ! "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]]; then
    echo "build: invalid version '$version'" >&2
    exit 2
fi

# stage <cms> <module-glob...>: copies the plugin files and installs the runtime autoloader.
stage() {
    local cms="$1"
    shift
    local dir="$dist/$cms/edgeperf"

    rm -rf "$dir"
    mkdir -p "$dir/modules"
    for module in "$@"; do
        cp -R "$root/modules/$module" "$dir/modules/"
    done
    cp "$root/composer.json" "$root/composer.lock" "$root/LICENSE" "$root/NOTICE" "$dir/"
    # Entry files (may include folders, e.g. Joomla's services/ and src/), with placeholders filled.
    cp -R "$root/build/$cms/." "$dir/"
    while IFS= read -r -d '' file; do
        sed -i -e "s/{{VERSION}}/$version/g" -e "s/{{DATE}}/$date/g" "$file"
    done < <(grep -rlZ '{{VERSION}}\|{{DATE}}' "$dir" --include='*.php' --include='*.xml' || true)

    # No runtime dependencies: this only writes vendor/autoload.php for the plugin's classes.
    (cd "$dir" && taskset -c 0-7 composer install --no-dev --no-plugins --no-scripts \
        --optimize-autoloader --classmap-authoritative --no-interaction --quiet)
    rm "$dir/composer.json" "$dir/composer.lock"

    # Same order, same times, no extra attributes (-X): byte-identical zips from the same commit.
    find "$dir" -exec touch -h -d "@$epoch" {} +
    (cd "$dist/$cms" && rm -f "$dist/edgeperf-$cms-$version.zip" \
        && find edgeperf -print | LC_ALL=C sort | zip -qX "$dist/edgeperf-$cms-$version.zip" -@)
    echo "build: $dist/edgeperf-$cms-$version.zip"
}

case "$target" in
    wordpress) stage wordpress edgeperf edgeperf-wordpress ;;
    joomla) stage joomla edgeperf edgeperf-joomla ;;
    all)
        stage wordpress edgeperf edgeperf-wordpress
        stage joomla edgeperf edgeperf-joomla
        ;;
    *)
        echo "build: unknown target '$target' (wordpress|joomla|all)" >&2
        exit 2
        ;;
esac

# Checksums of this version's packages, for whoever downloads them.
(cd "$dist" && sha256sum edgeperf-*-"$version".zip >SHA256SUMS)
echo "build: $dist/SHA256SUMS"
