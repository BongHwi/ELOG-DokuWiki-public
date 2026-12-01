#!/usr/bin/env bash
# Install verified frontend releases into a DokuWiki installation.
# Usage: ./install-frontend-assets.sh /path/to/dokuwiki [jsroot.tgz bootstrap.tgz]
set -euo pipefail
if [[ $# != 1 && $# != 3 ]]; then
    echo "Usage: $0 DOKUWIKI_DIR [JSROOT_TGZ BOOTSTRAP_TGZ]" >&2
    exit 2
fi
wiki=$1
[[ -d "$wiki/lib" ]] || { echo "Not a DokuWiki installation: $wiki" >&2; exit 1; }
assets="$wiki/lib/elog-assets"
mkdir -p "$assets"
jsroot_hash=417448f68da3dc72d18e95813b7217a514416392cd54c2f35e1d6a77b170ce05
bootstrap_hash=38cee936dbd80138de6775683149f22e9226fc2d654392337a921f53000c789e
installed() {
    local dir=$1 digest=$2
    [[ ! -L "$dir" && -f "$dir/.elog-release" && "$(<"$dir/.elog-release")" == "$digest" ]]
}
missing=()
for name in jsroot-7.8.0 bootstrap-5.3.3; do
    digest=$jsroot_hash
    if [[ $name == bootstrap-* ]]; then digest=$bootstrap_hash; fi
    if installed "$assets/$name" "$digest"; then continue; fi
    if [[ -e "$assets/$name" || -L "$assets/$name" ]]; then
        echo "Refusing to overwrite $assets/$name" >&2
        exit 1
    fi
    missing+=("$name")
done
if [[ ${#missing[@]} == 0 ]]; then echo "Frontend releases are already installed in $assets"; exit 0; fi
stage=$(mktemp -d "$assets/.install.XXXXXXXX")
trap 'rm -rf "$stage"' EXIT
if [[ $# == 3 ]]; then
    cp "$2" "$stage/jsroot.tgz"
    cp "$3" "$stage/bootstrap.tgz"
else
    curl -fsSL https://registry.npmjs.org/jsroot/-/jsroot-7.8.0.tgz -o "$stage/jsroot.tgz"
    curl -fsSL https://registry.npmjs.org/bootstrap/-/bootstrap-5.3.3.tgz -o "$stage/bootstrap.tgz"
fi
verify() {
    local expected=$1 file=$2 actual
    if command -v sha256sum >/dev/null 2>&1; then
        actual=$(sha256sum "$file"); actual=${actual%% *}
    else
        actual=$(shasum -a 256 "$file"); actual=${actual%% *}
    fi
    [[ "$actual" == "$expected" ]] || { echo "SHA-256 mismatch: $file" >&2; exit 1; }
}
verify "$jsroot_hash" "$stage/jsroot.tgz"
verify "$bootstrap_hash" "$stage/bootstrap.tgz"
mkdir "$stage/jsroot-7.8.0" "$stage/bootstrap-5.3.3"
tar -xzf "$stage/jsroot.tgz" -C "$stage/jsroot-7.8.0" --strip-components=1
# The full JSROOT package includes all dynamically imported modules and fonts.
tar -xzf "$stage/bootstrap.tgz" -C "$stage/bootstrap-5.3.3" --strip-components=1 package/LICENSE package/dist/css/bootstrap.min.css
mkdir "$stage/bootstrap-5.3.3/css"
mv "$stage/bootstrap-5.3.3/dist/css/bootstrap.min.css" "$stage/bootstrap-5.3.3/css/"
rmdir "$stage/bootstrap-5.3.3/dist/css" "$stage/bootstrap-5.3.3/dist"
printf '%s\n' "$jsroot_hash" > "$stage/jsroot-7.8.0/.elog-release"
printf '%s\n' "$bootstrap_hash" > "$stage/bootstrap-5.3.3/.elog-release"
for name in "${missing[@]}"; do
    digest=$(<"$stage/$name/.elog-release")
    # Rename into the parent. A simultaneous installer may already have installed this version.
    mv "$stage/$name" "$assets/" || installed "$assets/$name" "$digest"
done
echo "Installed verified frontend assets in $assets"
