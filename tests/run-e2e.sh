#!/bin/bash
# Build the image and run the checks in a disposable wiki with its bundled demo.
# --workflows selects the shift logging, export and XML-RPC workflows.
# The repository's data/ directory is not touched.
# usage: tests/run-e2e.sh [--workflows] [report file]      (default: tests/e2e-report.txt)
set -euo pipefail
cd "$(dirname "$0")/.."
workflows_only=false
if [[ ${1:-} == --workflows ]]; then workflows_only=true; shift; fi
REPORT=${1:-tests/e2e-report.txt}
NAME=elog-e2e-$$; IMAGE=elog-dokuwiki-e2e
REG_NAME="$NAME-registration"
trap 'docker rm -f "$NAME" "$REG_NAME" >/dev/null 2>&1 || true' EXIT

image_id=$(docker build -q -t "$IMAGE" .)
if $workflows_only && [[ -n ${ELOG_BROWSER:-} ]]; then
    docker run -d --name "$NAME" -p 127.0.0.1::80 "$image_id" >/dev/null
else
    docker run -d --name "$NAME" "$image_id" >/dev/null
fi
docker cp tests/. "$NAME":/tmp/elog-tests/
docker cp bin/. "$NAME":/tmp/elog-cli/

PW="e2e-$(head -c 12 /dev/urandom | base64 | tr -dc 'a-zA-Z0-9')"
docker exec -i -e E2E_PW="$PW" "$NAME" bash -s <<'SETUP'
set -e
cd /var/www/html
hash=$(php -r 'echo password_hash(getenv("E2E_PW"), PASSWORD_BCRYPT);')
printf 'e2e_admin:%s:E2E Admin:admin@example.com:admin,user\ne2e_member:%s:E2E Member:member@example.com:member\ne2e_pending:%s:E2E Pending:pending@example.com:pending\n' "$hash" "$hash" "$hash" > conf/users.auth.php
printf '*\t@ALL\t1\n*\t@admin\t255\ndemo:*\t@member\t8\nworkflow:*\t@member\t8\nworkflow:82\t@ALL\t0\nprivate:*\t@ALL\t0\nprivate:*\t@admin\t255\n' > conf/acl.auth.php
printf "<?php\n\$conf['userewrite'] = 0;\n\$conf['mailfrom'] = '';\n\$conf['remote'] = 1;\n\$conf['remoteuser'] = '@member';\n" > conf/local.protected.php
mkdir -p data/pages/private && printf '====== private ======\n' > data/pages/private/start.txt
mkdir -p data/pages/workflow data/media/workflow
printf '====== Workflow ======\n' > data/pages/workflow/start.txt
chown -R www-data:www-data conf data
for i in $(seq 1 30); do curl -sf -o /dev/null http://127.0.0.1/doku.php && break; sleep 1; done
SETUP

rc=0
printf 'DokuWiki %s | PHP %s | %s\n' "$(docker exec "$NAME" cat /var/www/html/VERSION)" "$(docker exec "$NAME" php -r 'echo PHP_VERSION;')" "$(date -u '+%Y-%m-%d %H:%M UTC')" > "$REPORT"
if ! $workflows_only; then
    docker exec -e E2E_PW="$PW" "$NAME" bash /tmp/elog-tests/e2e-checks.sh http://127.0.0.1/doku.php /var/www/html /tmp/e2e-report.txt || rc=1
    docker exec "$NAME" cat /tmp/e2e-report.txt >> "$REPORT"
fi
for workflow in logbook edit media root archive workspace translation; do
    docker exec -e E2E_PW="$PW" "$NAME" bash "/tmp/elog-tests/$workflow-workflows.sh" | tee -a "$REPORT" || rc=1
done
docker run -d --name "$REG_NAME" --network none "$image_id" >/dev/null
docker cp tests/registration-workflows.sh "$REG_NAME":/tmp/registration-workflows.sh
docker exec -e E2E_PW="$PW" "$REG_NAME" bash /tmp/registration-workflows.sh | tee -a "$REPORT" || rc=1
docker exec -e ELOG_URL=http://127.0.0.1 -e ELOG_USER=e2e_member -e ELOG_PASS="$PW" "$NAME" \
    bash /tmp/elog-tests/xmlrpc-workflows.sh /tmp/elog-cli /var/www/html /tmp/xmlrpc-report.txt || rc=1
docker exec "$NAME" cat /tmp/xmlrpc-report.txt >> "$REPORT"
if $workflows_only && [[ -n ${ELOG_BROWSER:-} ]]; then
    browser_port=$(docker port "$NAME" 80/tcp | sed -n 's/^127\.0\.0\.1://p' | head -1)
    if [[ -z $browser_port ]]; then
        echo '[FAIL] Could not find the local browser test port' | tee -a "$REPORT"
        rc=1
    else
        ELOG_TEST_BASE="http://127.0.0.1:$browser_port/doku.php" ELOG_TEST_PASSWORD="$PW" \
            node tests/offline-root.mjs 2>&1 | tee -a "$REPORT" || rc=1
    fi
fi
errors=$(docker logs "$NAME" 2>&1 | grep -cE 'PHP (Fatal|Parse|Warning)' || true)
echo "PHP errors in the container log: $errors" | tee -a "$REPORT"
if [[ $errors != 0 ]]; then rc=1; fi
registration_errors=$(docker logs "$REG_NAME" 2>&1 | grep -cE 'PHP (Fatal|Parse|Warning)' || true)
echo "PHP errors in the registration container log: $registration_errors" | tee -a "$REPORT"
if [[ $registration_errors != 0 ]]; then rc=1; fi
echo "report: $REPORT"
exit "$rc"
