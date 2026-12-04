#!/usr/bin/env bash
# Run only against a disposable wiki. Usage: xmlrpc-workflows.sh CLIENT_DIR WIKI_DIR REPORT
# ELOG_URL, ELOG_USER and ELOG_PASS identify a member with posting rights in demo.
set -uo pipefail

client_dir=$1
wiki_dir=$2
report=$3
ns=${E2E_PUB:-demo}
work=$(mktemp -d)
cp "$wiki_dir/conf/acl.auth.php" "$work/acl.auth.php"
cleanup() {
  cp "$work/acl.auth.php" "$wiki_dir/conf/acl.auth.php"
  rm -rf "$wiki_dir/data/pages/xmlrpcstart" "$wiki_dir/data/meta/xmlrpcstart" "$wiki_dir/data/attic/xmlrpcstart" "$work"
}
trap cleanup EXIT
pass=0
fail=0
: > "$report"

check() {
  if "$@"; then
    pass=$((pass + 1))
    printf '[PASS] %s\n' "$label" | tee -a "$report"
  else
    fail=$((fail + 1))
    printf '[FAIL] %s\n' "$label" | tee -a "$report"
  fi
}

post() {
  bash "$client_dir/elog_post.sh" --ns "$ns" --type General --tags e2e \
    --subject "$1" --body "$2" "${@:3}"
}
page_id() { sed -n 's/^Created: //p' "$1"; }
page_file() { printf '%s/data/pages/%s.txt' "$wiki_dir" "${1//:/\/}"; }

printf 'GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;' > "$work/p.gif"

label='Basic authentication creates a page with an image'
check env ELOG_AUTH=basic bash -c '"$@"' _ "$client_dir/elog_post.sh" \
  --ns "$ns" --type General --tags e2e --subject 'XML-RPC basic' \
  --body 'XML-RPC basic body' --image "$work/p.gif" > "$work/basic.out" 2> "$work/basic.err"
id=$(page_id "$work/basic.out")
label='Basic post reports its page ID'
check test -n "$id"
label='Basic post stores its body'
check grep -qF 'XML-RPC basic body' "$(page_file "$id")"
label='Basic post stores its attachment'
check bash -c 'compgen -G "$1/data/media/$2/${3}_*_p.gif" >/dev/null' _ "$wiki_dir" "${ns//:/\/}" "${id##*:}"

# Two same-named files and multiple objects must retain their exact identities.
mkdir -p "$work/root1" "$work/root2"
cp "$wiki_dir/data/media/demo/3_0_0_qa_hist_example.root" "$work/root1/run.root"
cp "$work/root1/run.root" "$work/root2/run.root"
label='ROOT selections post successfully'
check post 'XML-RPC ROOT' 'ROOT body' --image "$work/root1/run.root" \
  --root-plot "$work/root1/run.root" 'canvas_test' \
  --root-plot "$work/root1/run.root" 'dir/a,b:c;1' \
  --root-plot "$work/root2/run.root" 'canvas_test' > "$work/root.out" 2> "$work/root.err"
id=$(page_id "$work/root.out")
label='ROOT selections store exact file identities and object paths'
check php -r '
  $s=file_get_contents($argv[1]);
  if (!preg_match("/^RootPlots: json:(.*)$/m",$s,$m)) exit(1);
  $p=json_decode($m[1],true);
  if (count($p ?? []) !== 3 || $p[0]["path"] !== "canvas_test" || $p[1]["path"] !== "dir/a,b:c;1" || $p[2]["path"] !== "canvas_test" || $p[0]["suffix"] !== $p[1]["suffix"] || $p[0]["suffix"] === $p[2]["suffix"]) exit(1);
  foreach ([$p[0],$p[2]] as $item) if (!is_file($argv[2]."/".$argv[3]."_".$item["suffix"])) exit(1);
  $files=glob($argv[2]."/".$argv[3]."_*.root"); exit(count($files) === 2 ? 0 : 1);
' "$(page_file "$id")" "$wiki_dir/data/media/${ns//:/\/}" "${id##*:}"

export ELOG_AUTH=cookie
export ELOG_COOKIEJAR="$work/stale.jar"
printf '# Netscape HTTP Cookie File\n127.0.0.1\tFALSE\t/\tFALSE\t1\tDokuWiki\texpired\n' > "$ELOG_COOKIEJAR"
label='Cookie authentication refreshes an expired cookie jar'
check post 'XML-RPC cookie' 'XML-RPC cookie body' > "$work/cookie.out" 2> "$work/cookie.err"
id=$(page_id "$work/cookie.out")
label='Cookie post stores its body'
check grep -qF 'XML-RPC cookie body' "$(page_file "$id")"

label='Incorrect cookie credentials fail even with an existing session'
check bash -c '! ELOG_PASS=incorrect "$1/elog_post.sh" --ns "$2" --type General --tags e2e --subject denied --body denied > "$3" 2>&1' _ "$client_dir" "$ns" "$work/login-denied.out"
label='Failed cookie login reports the error'
check grep -qF 'dokuwiki.login failed' "$work/login-denied.out"

host=${ELOG_URL#*://}
host=${host%%/*}
host=${host%%:*}
printf 'machine %s\n login %s\n password %s\n' "$host" "$ELOG_USER" "$ELOG_PASS" > "$work/netrc"
chmod 600 "$work/netrc"
label='Cookie authentication accepts netrc credentials'
check env -u ELOG_USER -u ELOG_PASS ELOG_NETRC="$work/netrc" \
  bash "$client_dir/elog_post.sh" --ns "$ns" --type General --tags e2e \
  --subject 'XML-RPC netrc' --body 'XML-RPC netrc body' > "$work/netrc.out" 2> "$work/netrc.err"
id=$(page_id "$work/netrc.out")
label='Netrc cookie post stores its body'
check grep -qF 'XML-RPC netrc body' "$(page_file "$id")"
unset ELOG_COOKIEJAR

export ELOG_AUTH=basic
post 'XML-RPC parallel 1' 'parallel body 1' > "$work/parallel1.out" 2> "$work/parallel1.err" &
pid1=$!
post 'XML-RPC parallel 2' 'parallel body 2' > "$work/parallel2.out" 2> "$work/parallel2.err" &
pid2=$!
label='First concurrent post succeeds'
check wait "$pid1"
label='Second concurrent post succeeds'
check wait "$pid2"
id1=$(page_id "$work/parallel1.out")
id2=$(page_id "$work/parallel2.out")
label='Concurrent posts receive distinct IDs'
check bash -c '[[ -n "$1" && -n "$2" && "$1" != "$2" ]]' _ "$id1" "$id2"
label='First concurrent body is retained'
check grep -qF 'parallel body 1' "$(page_file "$id1")"
label='Second concurrent body is retained'
check grep -qF 'parallel body 2' "$(page_file "$id2")"

label='Posting without rights returns an error'
check bash -c '! "$1/elog_post.sh" --ns private --type General --tags e2e --subject denied --body denied > "$2" 2>&1' _ "$client_dir" "$work/denied.out"
label='Permission error is reported as an XML-RPC fault'
check grep -qF 'XML-RPC fault' "$work/denied.out"

mkdir -p "$wiki_dir/data/pages/xmlrpcstart"
chown www-data:www-data "$wiki_dir/data/pages/xmlrpcstart"
printf 'xmlrpcstart:*\t@member\t8\n' >> "$wiki_dir/conf/acl.auth.php"
cat > "$work/start.xml" <<'XML'
<?xml version="1.0"?><methodCall><methodName>wiki.putPage</methodName><params><param><value><string>xmlrpcstart:start</string></value></param><param><value><string>Unauthorized book introduction</string></value></param><param><value><struct/></value></param></params></methodCall>
XML
curl -fsS --user "$ELOG_USER:$ELOG_PASS" -H 'Content-Type: text/xml' --data-binary @"$work/start.xml" "$ELOG_URL/lib/exe/xmlrpc.php" > "$work/start-response"
label='Member cannot create a logbook start page through XML-RPC'
check test ! -f "$wiki_dir/data/pages/xmlrpcstart/start.txt"

printf 'Summary: %d passed, %d failed\n' "$pass" "$fail" | tee -a "$report"
[[ $fail -eq 0 ]]
