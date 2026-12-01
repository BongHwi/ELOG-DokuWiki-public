#!/usr/bin/env bash
# Exercise the in-place ACL archive procedure on a disposable logbook.
set -euo pipefail
cd /var/www/html
base=http://127.0.0.1/doku.php
book=completedrun
work=$(mktemp -d)
cp conf/acl.auth.php "$work/original-acl"
trap 'cp "$work/original-acl" conf/acl.auth.php; rm -rf "$work"' EXIT
mkdir -p "data/pages/$book/child" "data/media/$book"
printf '====== Completed run ======\n' > "data/pages/$book/start.txt"
printf '====== Subrun ======\n' > "data/pages/$book/child/start.txt"
printf '====== Shift result ======\n\nHandover measurement 301\n' > "data/pages/$book/1.txt"
cp data/media/demo/2_cat.jpg "data/media/$book/1_measurement.jpg"
chown -R www-data:www-data "data/pages/$book" "data/media/$book"
printf '%s:*\t@ALL\t0\n%s:*\t@member\t8\n%s:child:*\te2e_member\t8\n' "$book" "$book" "$book" >> conf/acl.auth.php
cp conf/acl.auth.php "$work/active-acl"
curl -fsS -c "$work/member" -o /dev/null -d do=login -d id=start -d u=e2e_member --data-urlencode "p=$E2E_PW" "$base"
form() { curl -fsS -b "$work/member" "$base?id=$1:start&do=newlog" > "$work/form"; }
check() {
    if "$@"; then echo "[PASS] $label"; else echo "[FAIL] $label"; exit 1; fi
}
no_form() { ! grep -Fq 'id="log_form"' "$work/form"; }
form "$book:child"
label='Active child namespace permits the named operator to post'; check grep -Fq 'id="log_form"' "$work/form"

# Reduce both the book group grant and the more-specific individual grant.
awk -v book="$book" 'BEGIN {OFS="\t"} ($1 == book ":*" || $1 == book ":child:*") && $3 > 1 {$3=1} {print}' "$work/active-acl" > conf/acl.auth.php
form "$book"
label='Archived logbook no longer offers the posting form'; check no_form
form "$book:child"
label='Archived child no longer offers the posting form to its previous writer'; check no_form
curl -fsS -b "$work/member" "$base?id=$book:1" > "$work/entry"
label='Archiving preserves the entry at its original address'; check grep -Fq 'Handover measurement 301' "$work/entry"
curl -fsSL -b "$work/member" "http://127.0.0.1/lib/exe/fetch.php?media=$book:1_measurement.jpg" > "$work/file"
label='Archiving preserves the original attachment bytes'; check cmp "data/media/$book/1_measurement.jpg" "$work/file"
curl -sS "$base?id=start" > "$work/guest-home"
label='Archiving keeps the private logbook off the guest home page'
if grep -Fqi "$book" "$work/guest-home"; then echo "[FAIL] $label"; exit 1; else echo "[PASS] $label"; fi
cp "$work/active-acl" conf/acl.auth.php
form "$book:child"
label='Restoring the prior ACL restores the operator posting form'; check grep -Fq 'id="log_form"' "$work/form"
