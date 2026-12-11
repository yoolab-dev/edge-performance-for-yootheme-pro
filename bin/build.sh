#!/usr/bin/env bash
# Builds installable packages into dist/: edgeperf-wordpress-<version>.zip and
# edgeperf-joomla-<version>.zip. Replaces the Starter Plugin's Taskfile (no go-task needed).
#
# Usage: bin/build.sh [wordpress|joomla|all] [version]   (default: all, 0.0.0-dev)
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
target="${1:-all}"
version="${2:-0.0.0-dev}"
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
        sed -i -e "s/{{VERSION}}/$version/g" -e "s/{{DATE}}/$(date -u +%Y-%m-%d)/g" "$file"
    done < <(grep -rlZ '{{VERSION}}\|{{DATE}}' "$dir" --include='*.php' --include='*.xml' || true)

    # No runtime dependencies: this only writes vendor/autoload.php for the plugin's classes.
    (cd "$dir" && taskset -c 0-7 composer install --no-dev --no-plugins --no-scripts \
        --optimize-autoloader --classmap-authoritative --no-interaction --quiet)
    rm "$dir/composer.json" "$dir/composer.lock"

    (cd "$dist/$cms" && rm -f "$dist/edgeperf-$cms-$version.zip" && zip -qr "$dist/edgeperf-$cms-$version.zip" edgeperf)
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
