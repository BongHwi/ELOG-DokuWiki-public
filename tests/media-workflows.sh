#!/usr/bin/env bash
# Runs after logbook-workflows.sh in the disposable instance.
set -euo pipefail
base=http://127.0.0.1/doku.php
root=/var/www/html
work=$(mktemp -d)
cp "$root/conf/acl.auth.php" "$work/original-acl"
cp "$root/conf/users.auth.php" "$work/original-users"
trap 'cp "$work/original-acl" "$root/conf/acl.auth.php"; cp "$work/original-users" "$root/conf/users.auth.php"; rm -rf "$work"' EXIT
check() { if "$@"; then echo "[PASS] $label"; else echo "[FAIL] $label"; exit 1; fi; }
has() { grep -Fq -- "$1" "$2"; }
cat > "$root/data/pages/workflow/80.txt" <<'PAGE'
Type: General
Author: Media Operator
Subject: Media workflow fixture

====== Media workflow fixture ======

Original entry text.
PAGE
chown www-data:www-data "$root/data/pages/workflow/80.txt"
cp "$root/data/pages/workflow/80.txt" "$work/original"
curl -fsS -c "$work/member" --data-urlencode do=login --data-urlencode id=start --data-urlencode u=e2e_member --data-urlencode "p=$E2E_PW" "$base" > /dev/null
curl -fsS -b "$work/member" "$base?id=workflow:80&do=attach" > "$work/form"
label='Upload-capable member can open the attachment form'; check has 'Add Attachment' "$work/form"
token=$(sed -n 's/.*name="sectok" value="\([^"]*\)".*/\1/p' "$work/form" | head -1)
member_token=$token
printf 'ordinary ROOT fixture\n' > "$work/sample.root"
for i in 1 2; do
    curl -fsSL -b "$work/member" -F do=attach_save -F id=workflow:80 -F real_id=workflow:80 -F "sectok=$token" -F "log_images[]=@$work/sample.root" "$base" > "$work/result"
    label="Attachment $i reports success"; check has 'attachment(s) added' "$work/result"
done
label='Repeated filenames retain both attachments'; check test "$(find "$root/data/media/workflow" -name '80_*_sample.root' | wc -l)" -eq 2
label='Adding attachments leaves the entry text unchanged'; check cmp "$work/original" "$root/data/pages/workflow/80.txt"
curl -fsS -c "$work/admin" --data-urlencode do=login --data-urlencode id=start --data-urlencode u=e2e_admin --data-urlencode "p=$E2E_PW" "$base" > /dev/null
curl -fsS -b "$work/admin" "$base?id=workflow:80&do=attach" > "$work/admin-form"
label='Administrator can open the attachment form'; check has 'Add Attachment' "$work/admin-form"
# A create-only account can submit text, while upload controls stay hidden.
hash=$(awk -F: '$1 == "e2e_member" {print $2}' "$root/conf/users.auth.php")
printf 'e2e_writer:%s:E2E Writer:writer@example.com:writer\n' "$hash" >> "$root/conf/users.auth.php"
printf 'workflow:*\t@writer\t4\n' >> "$root/conf/acl.auth.php"
curl -fsS -c "$work/writer" --data-urlencode do=login --data-urlencode id=start --data-urlencode u=e2e_writer --data-urlencode "p=$E2E_PW" "$base" > /dev/null
curl -fsS -b "$work/writer" "$base?id=workflow:start&do=newlog" > "$work/writer-form"
label='Create-only writer can open a new entry'; check has 'id="log_form"' "$work/writer-form"
label='Create-only writer does not see image upload controls'; check has '<div class="mb-3" hidden><label class="form-label fw-bold">Add Images' "$work/writer-form"
token=$(sed -n 's/.*name="sectok" value="\([^"]*\)".*/\1/p' "$work/writer-form" | head -1)
curl -fsS -o /dev/null -b "$work/writer" -F do=newlog_save -F id=workflow:start -F "sectok=$token" -F 'log_subject=Create-only text workflow' -F 'log_content=Text remains available' "$base"
label='Create-only writer can save text'; check grep -lFq 'Create-only text workflow' "$root"/data/pages/workflow/*.txt
# The normal media manager continues to support ordinary wiki media.
printf 'playground:*\t@member\t8\n' >> "$root/conf/acl.auth.php"
curl -fsS -b "$work/member" -F ns=playground -F "sectok=$member_token" -F "upload=@$work/sample.root" \
    http://127.0.0.1/lib/exe/mediamanager.php > "$work/media-result"
label='Ordinary wiki media upload remains available'; check test -f "$root/data/media/playground/sample.root"

# Numbered filenames in the wiki root still follow the site's ordinary media policy.
manager=http://127.0.0.1/lib/exe/mediamanager.php
printf '*\t@member\t8\n' >> "$root/conf/acl.auth.php"
printf 'Replacement calibration fixture\n' > "$work/correction.root"
for file in sample.root correction.root; do
    curl -fsS -b "$work/member" -F "sectok=$member_token" -F ow=1 -F mediaid=25_standard.root \
        -F "upload=@$work/$file" "$manager" -o /dev/null
done
label='Unrelated numbered media in the wiki root retain normal revision behavior'
check cmp "$work/correction.root" "$root/data/media/25_standard.root"

# Maintenance is performed under the administrator's own session.
admin_token=$(sed -n 's/.*name="sectok" value="\([^"]*\)".*/\1/p' "$work/admin-form" | head -1)
attachment=$(find "$root/data/media/workflow" -name '80_*_sample.root' -print -quit)
media_name=${attachment##*/}
touch -d '2 minutes ago' "$attachment"
revision=$(stat -c %Y "$attachment")
curl -fsS -b "$work/admin" -F ns=workflow -F "sectok=$admin_token" -F ow=1 -F "mediaid=$media_name" \
    -F "upload=@$work/correction.root" "$manager" -o /dev/null
label='Administrator can revise a logbook attachment'
check cmp "$work/correction.root" "$attachment"
curl -fsS -b "$work/admin" -d ns=workflow -d mediado=restore -d "rev=$revision" \
    -d "image=workflow:$media_name" -d "sectok=$admin_token" "$manager" -o /dev/null
label='Administrator can restore the archived bytes'
check cmp "$work/sample.root" "$attachment"
