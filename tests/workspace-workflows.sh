#!/usr/bin/env bash
# Runs against the disposable wiki created by run-e2e.sh.
set -euo pipefail
base=http://127.0.0.1/doku.php
root=/var/www/html
work=$(mktemp -d)
book=workspacecheck
tagfile="$root/data/elog-workspace/$(printf %s "$book" | sha1sum | cut -d' ' -f1).json"
cp "$root/conf/acl.auth.php" "$work/acl"
cleanup() {
    cp "$work/acl" "$root/conf/acl.auth.php"
    rm -rf "$root/data/pages/$book" "$root/data/media/$book" "$root/data/meta/$book"
    rm -f "$tagfile" "$tagfile.lock"
    rm -rf "$work"
}
trap cleanup EXIT
check() {
    if "$@"; then echo "[PASS] $label"; else echo "[FAIL] $label"; exit 1; fi
}
has() { grep -Fq -- "$1" "$2"; }
lacks() { ! grep -Fq -- "$1" "$2"; }

mkdir -p "$root/data/pages/$book" "$root/data/media/$book"
printf '====== Workspace check ======\n' > "$root/data/pages/$book/start.txt"
for i in $(seq 1 23); do
    printf 'Type: Shift\nCategory: Test\nTags: qa\nAuthor: Test Operator\nSubject: Matching sample %s\n\n====== Matching sample %s ======\n\nSample body %s.\n' "$i" "$i" "$i" > "$root/data/pages/$book/$i.txt"
done
printf 'Type: Other\nCategory: Test\nSubject: Different sample\n\nOther body.\n' > "$root/data/pages/$book/24.txt"
printf 'sample attachment' > "$root/data/media/$book/1_notes.txt"
printf '%s:23\t@ALL\t0\n' "$book" >> "$root/conf/acl.auth.php"
chown -R www-data:www-data "$root/data/pages/$book" "$root/data/media/$book"

curl -fsS -c "$work/admin" --data-urlencode do=login --data-urlencode id=start --data-urlencode u=e2e_admin --data-urlencode "p=$E2E_PW" "$base" > /dev/null
curl -fsS -b "$work/admin" "$base?id=start" > "$work/home"
token=$(grep -o 'name="sectok" value="[^"]*"' "$work/home" | head -1 | cut -d'"' -f4)
version=$(grep -o 'name="book" value="workspacecheck"><input type="hidden" name="tag_version" value="[^"]*"' "$work/home" | cut -d'"' -f10)
label='Home uses the archive table'; check has '<table class="directory-list" aria-label="Logbooks">' "$work/home"
label='Home provides first and last entry columns'; check has 'First entry' "$work/home"
label='Home administration is grouped'; check has 'class="workspace-menu workspace-home-menu"' "$work/home"
label='Home menu offers editing'; check has '>Edit home</a>' "$work/home"
label='Home menu does not offer deletion'; check lacks '>Delete home</button>' "$work/home"
label='Administrator can create a logbook from the directory'; check has '<summary>Create logbook</summary>' "$work/home"
label='Home instructions appear above the directory'; check sh -c 'test "$(grep -n "Using this logbook" "$1" | head -1 | cut -d: -f1)" -lt "$(grep -n "directory-title" "$1" | head -1 | cut -d: -f1)"' _ "$work/home"
label='Administrator can edit the test book facets'; check test -n "$token"
label='Facet editor supplies a version'; check test -n "$version"
curl -fsS -b "$work/admin" --data-urlencode id=start --data-urlencode do=elog_tags --data-urlencode "sectok=$token" --data-urlencode "book=$book" --data-urlencode "tag_version=$version" --data-urlencode 'tags[group]=Detector' --data-urlencode 'tags[experiment]=Run A' --data-urlencode 'tags[site]=Lab' --data-urlencode 'tags[year]=2024' "$base" > /dev/null
curl -fsS "$base?id=start&directory_group=Detector&directory_experiment=Run%20A" > "$work/filtered-home"
label='Saved facets are readable and filter the directory'; check has '<a class="directory-book-name" href="/doku.php?id=workspacecheck:start">WORKSPACECHECK</a>' "$work/filtered-home"
label='Saved site appears in the directory'; check has '<b>Site</b> Lab' "$work/filtered-home"
cp "$tagfile" "$work/saved-tags"
curl -fsS -b "$work/admin" "$base?id=start" > "$work/saved-home"
version=$(grep -o 'name="book" value="workspacecheck"><input type="hidden" name="tag_version" value="[^"]*"' "$work/saved-home" | cut -d'"' -f10)
label='Saved facets have a current version'; check test -n "$version"

curl -fsS -c "$work/member" --data-urlencode do=login --data-urlencode id=start --data-urlencode u=e2e_member --data-urlencode "p=$E2E_PW" "$base" > /dev/null
curl -fsS -b "$work/member" "$base?id=start" > "$work/member-home"
label='Member cannot see the create logbook action'; check lacks '<summary>Create logbook</summary>' "$work/member-home"
curl -fsS "$base?id=help:start" > "$work/help"
label='Help describes the current print action'; check has 'Print / PDF' "$work/help"
label='Help describes thread ordering'; check has 'newest entry first' "$work/help"
label='Help title appears before the topic index'; check sh -c 'test "$(grep -n "id=\"help\"" "$1" | head -1 | cut -d: -f1)" -lt "$(grep -n "workspace-help-index" "$1" | head -1 | cut -d: -f1)"' _ "$work/help"
label='Help topic links to its section'; check sh -c 'grep -Fq "href=\"#quick_start\"" "$1" && grep -Fq "id=\"quick_start\"" "$1"' _ "$work/help"
label='Formatting examples leave the troubleshooting section navigable'; check has 'href="#getting_access_and_troubleshooting"' "$work/help"
curl -fsS -b "$work/member" "$base?id=workflow:start&do=newlog" > "$work/form"
member_token=$(grep -o 'name="sectok" value="[^"]*"' "$work/form" | head -1 | cut -d'"' -f4)
label='Member has a valid form token'; check test -n "$member_token"
curl -fsS -b "$work/member" --data-urlencode id=start --data-urlencode do=elog_tags --data-urlencode "sectok=$member_token" --data-urlencode "book=$book" --data-urlencode "tag_version=$version" --data-urlencode 'tags[group]=Unauthorized' "$base" > /dev/null
label='Member cannot change directory facets'; check cmp "$work/saved-tags" "$tagfile"
curl -fsS --data-urlencode id=start --data-urlencode do=elog_tags --data-urlencode "book=$book" --data-urlencode "tag_version=$version" --data-urlencode 'tags[group]=Unauthorized' "$base" > /dev/null
label='Guest cannot change directory facets'; check cmp "$work/saved-tags" "$tagfile"

curl -fsS "$base?id=demo:start&do=photos" > "$work/photos"
label='Only Photos is the current section in the photo gallery'
check test "$(grep 'class="workspace-section-link"' "$work/photos" | grep -o 'aria-current="page"' | wc -l)" -eq 1
label='Photos tab carries the current marker'; check has 'aria-current="page">Photos ' "$work/photos"
label='Photo card shows the attachment name and its source entry'
check sh -c 'grep -Fq ">2_cat.jpg</h2>" "$1" && grep -Fq "#2 · Image Upload Test" "$1"' _ "$work/photos"

query="id=$book:start&find_id=Matching%20sample&filter_type=Shift&filter_category=Test&filter_tag=qa"
for mode in full summary compact threaded; do
    curl -fsS "$base?$query&mode=$mode" > "$work/$mode"
    label="$mode view applies intersecting query and filters"; check has '22 entries' "$work/$mode"
    label="$mode view excludes a nonmatching subject"; check lacks 'Different sample' "$work/$mode"
    label="$mode view carries the query to entry links"; check has 'find_id=Matching%20sample' "$work/$mode"
done
curl -fsS "$base?id=$book:start&find_id=1&filter_type=Shift&mode=summary" > "$work/id-search"
label='ID search intersects with type'; check has 'Matching sample 1' "$work/id-search"
label='List offers a separate print link with active filters'; check grep -Eq 'href="[^"]*find_id=Matching%20sample[^\"]*elog_print=1" target="_blank"' "$work/summary"
label='Native entry stylesheet is linked'; check has 'entries.css' "$work/summary"
curl -fsS 'http://127.0.0.1/lib/tpl/elog/css/entries.css' > "$work/css"
label='Native entry stylesheet contains record layout'; check has '.elog-record' "$work/css"
curl -fsS "$base?$query&mode=summary&elog_print=1" > "$work/print"
label='Print includes every matching readable entry'; check test "$(grep -o '<article class="elog-record">' "$work/print" | wc -l)" -eq 22
label='Print includes active filters'; check has 'Find: Matching sample' "$work/print"
label='Print includes non-image attachment filename'; check has '1_notes.txt' "$work/print"
label='Print omits site navigation'; check lacks 'class="workspace-mast"' "$work/print"
label='Print omits list controls'; check lacks 'class="elog-list-controls"' "$work/print"
label='Print exposes an explicit print action'; check has 'window.print()' "$work/print"

# A logbook can retain all its numbered entries after its optional start page was deleted.
mv "$root/data/pages/$book/start.txt" "$work/start.txt"
curl -fsS "$base?id=$book:start" > "$work/virtual-book"
label='Existing logbook without a start page opens directly in Full'; check has 'elog-mode-full' "$work/virtual-book"
label='Virtual logbook retains its readable entries'; check has 'Matching sample' "$work/virtual-book"
label='Virtual book does not render a deleted-page notice'; check lacks 'This page does not exist anymore' "$work/virtual-book"
label='Virtual book does not render a missing-page notice'; check lacks 'This topic does not exist yet' "$work/virtual-book"
