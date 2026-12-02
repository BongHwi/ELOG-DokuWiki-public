#!/usr/bin/env bash
# Runs after logbook-workflows.sh in the disposable instance.
set -euo pipefail
base=http://127.0.0.1/doku.php
root=/var/www/html
work=$(mktemp -d)
cp "$root/conf/acl.auth.php" "$work/acl.auth.php"
trap 'cp "$work/acl.auth.php" "$root/conf/acl.auth.php"; rm -rf "$work"' EXIT
check() {
    if "$@"; then echo "[PASS] $label"; else echo "[FAIL] $label"; exit 1; fi
}
has() { grep -Fq -- "$1" "$2"; }

curl -fsS -c "$work/admin" --data-urlencode do=login --data-urlencode id=start --data-urlencode u=e2e_admin --data-urlencode "p=$E2E_PW" "$base" > /dev/null
curl -fsS -b "$work/admin" "$base?id=workflow:81" > "$work/display"
delete_digest=$(sed -n 's/.*name="source_digest" value="\([^"]*\)".*/\1/p' "$work/display" | head -1)
label='Entry opens in the shared document sheet'; check has '<article class="detail sheet workspace-entry">' "$work/display"
label='The document header owns entry actions'; check has 'class="entry-actions" aria-label="Entry actions"' "$work/display"
label='The document has a collapsible metadata panel'; check has '<details class="entry-panel" open>' "$work/display"
label='The logbook Entries tab is active on an entry'; check has 'aria-current="location">Entries ' "$work/display"
label='Displayed entry has a deletion digest'; check test -n "$delete_digest"
curl -fsS -b "$work/admin" "$base?id=workflow:81&do=edit" > "$work/form"
token=$(sed -n 's/.*name="sectok" value="\([^"]*\)".*/\1/p' "$work/form" | head -1)
digest=$(sed -n 's/.*name="source_digest" value="\([^"]*\)".*/\1/p' "$work/form" | head -1)
label='Edit form contains a source digest'; check test -n "$digest"
printf 'attachment retained' > "$root/data/media/workflow/81_retained.gif"
printf 'stale attachment' > "$work/stale.gif"
curl -fsSL -o "$work/saved" -b "$work/admin" -F do=edit_save -F id=workflow:81 -F real_id=workflow:81 -F "sectok=$token" -F "source_digest=$digest" -F 'log_subject=First correction' -F 'log_content=First body' "$base"
label='First correction is saved'; check has 'First body' "$root/data/pages/workflow/81.txt"
label='Imported author survives the edit'; check has 'Author: Shift Operator' "$root/data/pages/workflow/81.txt"
curl -fsS -b "$work/admin" -F do=edit_save -F id=workflow:81 -F real_id=workflow:81 -F "sectok=$token" -F "source_digest=$digest" -F 'log_subject=Stale correction' -F 'log_content=Stale body for copy' -F 'delete_images[]=81_retained.gif' -F "log_images[]=@$work/stale.gif;filename=stale.gif" "$base" > "$work/conflict"
label='Stale correction does not replace the first'; check has 'First body' "$root/data/pages/workflow/81.txt"
label='Conflict explains the failed save'; check has 'changed since you opened' "$work/conflict"
label='Conflict retains the submitted text for copying'; check has 'Stale body for copy' "$work/conflict"
label='Conflict does not delete attachments'; check test -f "$root/data/media/workflow/81_retained.gif"
label='Conflict does not add attachments'; check bash -c '! compgen -G "$1/81_*_stale.gif" >/dev/null' _ "$root/data/media/workflow"
curl -fsS -b "$work/admin" --data-urlencode do=delete_page --data-urlencode id=workflow:81 --data-urlencode "sectok=$token" --data-urlencode "source_digest=$delete_digest" "$base" > "$work/delete-conflict"
label='Stale deletion preserves the corrected entry'; check has 'First body' "$root/data/pages/workflow/81.txt"
label='Stale deletion reports the conflict'; check has 'changed since you opened' "$work/delete-conflict"
label='Stale deletion preserves attachments'; check test -f "$root/data/media/workflow/81_retained.gif"
curl -fsS -b "$work/admin" "$base?id=workflow:81" > "$work/current"
current_digest=$(sed -n 's/.*name="source_digest" value="\([^"]*\)".*/\1/p' "$work/current" | head -1)
curl -fsS -o /dev/null -b "$work/admin" --data-urlencode do=delete_page --data-urlencode id=workflow:81 --data-urlencode "sectok=$token" --data-urlencode "source_digest=$current_digest" "$base"
label='Current deletion removes the entry'; check test ! -f "$root/data/pages/workflow/81.txt"
label='Entry deletion retains attachments'; check test -f "$root/data/media/workflow/81_retained.gif"
curl -fsS -b "$work/admin" "$base?id=start" > "$work/home"
label='Home does not offer whole-book deletion'; check bash -c '! grep -Fq "delete_logbook" "$1"' _ "$work/home"

# Start-page permissions and namespace posting permissions can differ.
printf 'workflow:start\t@member\t1\n' >> "$root/conf/acl.auth.php"
curl -fsS -c "$work/member" --data-urlencode do=login --data-urlencode id=start --data-urlencode u=e2e_member --data-urlencode "p=$E2E_PW" "$base" > /dev/null
curl -fsS -b "$work/member" "$base?id=workflow:start" > "$work/read-start"
label='Read-only start exposes New Log when namespace permits posting'; check has 'do=newlog' "$work/read-start"
curl -fsS -b "$work/member" "$base?id=workflow:start&do=newlog" > "$work/read-form"
label='Read-only start opens posting form'; check has 'id="log_form"' "$work/read-form"
sed -i 's/^workflow:\*	@member	8$/workflow:*	@member	1/; s/^workflow:start	@member	1$/workflow:start	@member	8/' "$root/conf/acl.auth.php"
curl -fsS -b "$work/member" "$base?id=workflow:start" > "$work/no-post"
label='Writable start does not expose New Log without namespace create'; check bash -c '! grep -Fq "do=newlog" "$1"' _ "$work/no-post"
curl -fsS -b "$work/member" "$base?id=workflow:start&do=newlog" > "$work/no-form"
label='Namespace without create cannot open posting form'; check bash -c '! grep -Fq "id=\"log_form\"" "$1"' _ "$work/no-form"
