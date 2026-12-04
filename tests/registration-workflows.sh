#!/usr/bin/env bash
# Run only inside a disposable, network-isolated wiki container.
set -euo pipefail
base=http://127.0.0.1/doku.php
root=/var/www/html
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
check() {
    if "$@"; then echo "[PASS] $label"; else echo "[FAIL] $label"; exit 1; fi
}
has() { grep -Fq -- "$1" "$2"; }
user_group() { awk -F: '$1 == "e2e_new_user" { print $5 }' "$root/conf/users.auth.php"; }

# Keep the image's registration and default-group settings. Disable CAPTCHA
# and notifications only in this isolated fixture, with no outbound network.
hash=$(php -r 'echo password_hash(getenv("E2E_PW"), PASSWORD_BCRYPT);')
printf 'e2e_admin:%s:E2E Admin:admin@example.invalid:admin,user\n' "$hash" > "$root/conf/users.auth.php"
printf '*\t@ALL\t1\n*\t@admin\t255\ndemo:*\t@member\t8\n' > "$root/conf/acl.auth.php"
printf "<?php\n\$conf['userewrite'] = 0;\n\$conf['registernotify'] = '';\n\$conf['notify'] = '';\n\$conf['mailfrom'] = '';\n" > "$root/conf/local.protected.php"
printf "<?php\n\$plugins['captcha'] = 0;\n" > "$root/conf/plugins.local.php"
chown -R www-data:www-data "$root/conf" "$root/data"
for i in $(seq 1 30); do curl -sf -o /dev/null "$base" && break; sleep 1; done

registration_password="$E2E_PW-user-chosen"
curl -fsS -c "$work/new-user" "$base?id=start&do=register" > "$work/register"
label='Registration form lets the user choose a password'; check has 'name="pass"' "$work/register"
label='Registration form asks for password confirmation'; check has 'name="passchk"' "$work/register"
registration_token=$(grep -o 'name="sectok" value="[^"]*"' "$work/register" | head -1 | cut -d'"' -f4)
label='Registration form includes the native security token field'; check has 'name="sectok"' "$work/register"
curl -fsS -b "$work/new-user" -c "$work/new-user" --data-urlencode id=start --data-urlencode do=register \
    --data-urlencode save=1 --data-urlencode "sectok=$registration_token" --data-urlencode login=e2e_new_user \
    --data-urlencode 'fullname=New Test User' --data-urlencode 'email=new-user@example.invalid' \
    --data-urlencode "pass=$registration_password" --data-urlencode "passchk=$registration_password" "$base" > "$work/registered"
label='Registration creates the account in the pending group'; check test "$(user_group)" = pending

curl -fsS -b "$work/new-user" -c "$work/new-user" --data-urlencode id=start --data-urlencode do=login \
    --data-urlencode u=e2e_new_user --data-urlencode "p=$registration_password" "$base" > /dev/null
curl -fsS -b "$work/new-user" "$base?id=demo:start" > "$work/pending"
label='New account can log in with its chosen password'; check has 'New Test User' "$work/pending"
label='Pending account does not see New Log'; check bash -c '! grep -Fq ">New Log</a>" "$1"' _ "$work/pending"
curl -fsS -b "$work/new-user" "$base?id=demo:start&do=newlog" > "$work/pending-form"
label='Pending account cannot open the entry form'; check bash -c '! grep -Fq "id=\"log_form\"" "$1"' _ "$work/pending-form"
curl -fsS -b "$work/new-user" "$base?id=start&do=profile" > "$work/pending-profile"
pending_token=$(grep -o 'name="sectok" value="[^"]*"' "$work/pending-profile" | head -1 | cut -d'"' -f4)
label='Pending account has a valid security token'; check test -n "$pending_token"
curl -fsS -o /dev/null -b "$work/new-user" -F id=demo:start -F do=newlog_save -F "sectok=$pending_token" \
    -F 'log_subject=Pending registration write attempt' -F 'log_content=Should not be saved.' "$base"
label='Pending account cannot save an entry directly'; check bash -c '! grep -lF "Subject: Pending registration write attempt" "$1"/*.txt >/dev/null' _ "$root/data/pages/demo"

curl -fsS -c "$work/admin" --data-urlencode id=start --data-urlencode do=login \
    --data-urlencode u=e2e_admin --data-urlencode "p=$E2E_PW" "$base" > /dev/null
curl -fsS -b "$work/admin" "$base?id=start&do=admin&page=usermanager" > "$work/admin-users"
admin_token=$(grep -o 'name="sectok" value="[^"]*"' "$work/admin-users" | head -1 | cut -d'"' -f4)
label='Administrator user manager provides a security token'; check test -n "$admin_token"
curl -fsS -G -b "$work/admin" --data-urlencode id=start --data-urlencode do=admin \
    --data-urlencode page=usermanager --data-urlencode 'fn[edit][e2e_new_user]=1' \
    --data-urlencode "sectok=$admin_token" "$base" > "$work/admin-edit"
label='Administrator can open the new user in User Manager'; check has 'name="userid_old"' "$work/admin-edit"
curl -fsS -b "$work/admin" --data-urlencode id=start --data-urlencode do=admin --data-urlencode page=usermanager \
    --data-urlencode 'fn[modify]=1' --data-urlencode "sectok=$admin_token" --data-urlencode userid_old=e2e_new_user \
    --data-urlencode userid=e2e_new_user --data-urlencode 'username=New Test User' \
    --data-urlencode 'usermail=new-user@example.invalid' --data-urlencode usergroups=member "$base" > "$work/admin-saved"
label='Administrator approves the member group'; check test "$(user_group)" = member

# Group updates invalidate sessions, so log in again using the same password.
curl -fsS -c "$work/approved" --data-urlencode id=start --data-urlencode do=login \
    --data-urlencode u=e2e_new_user --data-urlencode "p=$registration_password" "$base" > /dev/null
curl -fsS -b "$work/approved" "$base?id=demo:start&do=newlog" > "$work/approved-form"
label='Approved user logs in with the same password and opens New Log'; check has 'id="log_form"' "$work/approved-form"
user_token=$(grep -o 'name="sectok" value="[^"]*"' "$work/approved-form" | head -1 | cut -d'"' -f4)
curl -fsS -o /dev/null -b "$work/approved" -F id=demo:start -F do=newlog_save -F "sectok=$user_token" \
    -F 'log_subject=Registration approval workflow' -F 'log_content=Created by the approved account.' "$base"
label='Approved user can save a log entry'; check bash -c 'grep -lF "Subject: Registration approval workflow" "$1"/*.txt >/dev/null' _ "$root/data/pages/demo"
