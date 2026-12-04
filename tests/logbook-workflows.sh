#!/usr/bin/env bash
# Runs inside the disposable instance created by run-e2e.sh.
set -euo pipefail
base=http://127.0.0.1/doku.php
root=/var/www/html
work=$(mktemp -d)
trap 'rm -rf "$work" "$root/data/pages/threadcheck" "$root/data/meta/threadcheck"' EXIT
check() {
    if "$@"; then echo "[PASS] $label"; else echo "[FAIL] $label"; exit 1; fi
}
has() { grep -Fq -- "$1" "$2"; }

# A reply to an old thread makes that whole thread the most recent one.
# The parent remains before its replies even when they cross day boundaries.
mkdir -p "$root/data/pages/threadcheck"
printf '====== Thread fixture ======\n' > "$root/data/pages/threadcheck/start.txt"
printf 'Subject: Old root\n\n====== Old root ======\n' > "$root/data/pages/threadcheck/1.txt"
printf 'Subject: New root\n\n====== New root ======\n' > "$root/data/pages/threadcheck/2.txt"
printf 'ReplyTo: 1\nSubject: First reply\n\n====== First reply ======\n' > "$root/data/pages/threadcheck/3.txt"
printf 'ReplyTo: 3\nSubject: Nested reply\n\n====== Nested reply ======\n' > "$root/data/pages/threadcheck/4.txt"
printf 'ReplyTo: 1\nSubject: Second reply\n\n====== Second reply ======\n' > "$root/data/pages/threadcheck/5.txt"
php -r '
    define("DOKU_INC", $argv[1] . "/");
    require_once DOKU_INC . "inc/init.php";
    foreach ([1 => 2019, 2 => 2020, 3 => 2021, 4 => 2023, 5 => 2022] as $id => $year) {
        $created = gmmktime(12, 0, 0, 1, 1, $year);
        // The newer standalone thread was edited after all five entries were posted.
        $modified = $id === 2 ? $created + 10 * 365 * 86400 : $created;
        if (!p_set_metadata("threadcheck:" . $id, ["date" => ["created" => $created, "modified" => $modified]])) exit(1);
    }
' "$root"
chown -R www-data:www-data "$root/data/pages/threadcheck" "$root/data/meta/threadcheck"
curl -fsS "$base?id=threadcheck:start&mode=threaded&limit=all" > "$work/threaded"
label='Threaded view orders threads by the newest reply and keeps replies under their parents'
check php -r '$html=file_get_contents($argv[1]); $titles=["Old root", "First reply", "Nested reply", "Second reply", "New root"]; $last=-1; foreach($titles as $title) { $at=strpos($html, ">" . $title . "</a>"); if($at === false || $at <= $last) exit(1); $last=$at; }' "$work/threaded"
label='Threaded date headings follow thread activity'
check php -r '$html=file_get_contents($argv[1]); if(!preg_match("~<h2 class=\"elog-record-day date-label\"><time datetime=\"([^\"]+)\"~", $html, $m) || $m[1] !== "2023-01-01") exit(1);' "$work/threaded"
curl -fsS "$base?id=threadcheck:start&mode=threaded&limit=all&find_id=reply" > "$work/filtered-threaded"
label='Filtered replies remain ordered as visible threads'
check php -r '$html=file_get_contents($argv[1]); $first=strpos($html, ">First reply</a>"); $nested=strpos($html, ">Nested reply</a>"); $next=strpos($html, ">Second reply</a>"); if($first === false || $nested === false || $next === false || !($first < $nested && $nested < $next)) exit(1);' "$work/filtered-threaded"

# An imported CLI page may have a blank line before its title. Labels in
# shift notes and code blocks are data, including labels that look like headers.
cat > "$root/data/pages/workflow/81.txt" <<'PAGE'
Type: Shift Summary
Tags:
Author: Shift Operator
Subject: Workflow fixture

====== Workflow fixture ======

<code>
Category: the operator typed this
ReplyTo: handwritten note
</code>
PAGE
printf '====== Operating procedure ======\n' > "$root/data/pages/workflow/procedure.txt"
printf '====== Another page ======\n' > "$root/data/pages/workflow/82.txt"
# A ROOT file left behind by a retired entry must reserve its number.
touch "$root/data/media/workflow/93_example.root"
chown www-data:www-data "$root"/data/pages/workflow/*.txt

curl -fsS "$base?id=workflow:start&mode=full&limit=all" > "$work/list"
label='Full view keeps metadata-like lines in entry content'; check has 'Category: the operator typed this' "$work/list"
label='All remains selected'; check has 'value="all" selected' "$work/list"
label='Restricted page is excluded from the readable entries'; check test "$(grep -c 'Another page' "$work/list" || true)" = 0
label='Listing excludes ordinary wiki pages'; check test "$(grep -c 'Operating procedure' "$work/list" || true)" = 0
curl -fsS "$base?id=workflow:81" > "$work/entry"
label='Entry view keeps the original code block'; check has 'ReplyTo: handwritten note' "$work/entry"

curl -fsS -c "$work/member" --data-urlencode do=login --data-urlencode id=start --data-urlencode u=e2e_member --data-urlencode "p=$E2E_PW" "$base" > /dev/null
curl -fsS -b "$work/member" "$base?id=workflow:start&do=newlog" > "$work/form"
label='New Log opens the member form'; check has 'id="log_form"' "$work/form"
token=$(sed -n 's/.*name="sectok" value="\([^"]*\)".*/\1/p' "$work/form" | head -1)
label='Entry form exposes the shared source editor'; check has 'data-elog-editor' "$work/form"
label='Entry editor offers a writing and preview control'; check has 'data-editor-preview' "$work/form"
curl -sS -b "$work/member" --data-urlencode do=elog_preview --data-urlencode id=workflow:start \
    --data-urlencode "sectok=$token" --data-urlencode editor_scope=book --data-urlencode 'log_content=**book preview**' \
    -o "$work/forbidden-preview" -w '%{http_code}' "$base" > "$work/preview-status"
label='A member cannot use the book information preview'; check test "$(cat "$work/preview-status")" = 403
curl -fsS -c "$work/admin" --data-urlencode do=login --data-urlencode id=start --data-urlencode u=e2e_admin --data-urlencode "p=$E2E_PW" "$base" > /dev/null
curl -fsS -b "$work/admin" "$base?id=workflow:start&do=elog_book_info_edit" > "$work/book-editor"
admin_token=$(sed -n 's/.*name="sectok" value="\([^"]*\)".*/\1/p' "$work/book-editor" | head -1)
label='Book information form exposes the shared source editor'; check has 'data-elog-editor' "$work/book-editor"
curl -fsS -b "$work/admin" --data-urlencode do=elog_preview --data-urlencode id=workflow:start \
    --data-urlencode "sectok=$admin_token" --data-urlencode editor_scope=book --data-urlencode 'log_content=**book preview**' "$base" > "$work/book-preview"
label='Book information preview uses the wiki renderer'; check has '<strong>book preview</strong>' "$work/book-preview"
curl -sS -b "$work/admin" --data-urlencode do=elog_preview --data-urlencode id=help:start \
    --data-urlencode "sectok=$admin_token" --data-urlencode editor_scope=book --data-urlencode 'log_content=preview' \
    -o "$work/invalid-preview" -w '%{http_code}' "$base" > "$work/preview-status"
label='Book information preview rejects a non-logbook target'; check test "$(cat "$work/preview-status")" = 403
curl -fsS -b "$work/member" --data-urlencode do=elog_preview --data-urlencode id=workflow:start \
    --data-urlencode "sectok=$token" --data-urlencode 'log_content=//shift note//' "$base" > "$work/preview"
label='Preview uses the DokuWiki renderer'; check has '<em>shift note</em>' "$work/preview"
post() {
    curl -fsS -o /dev/null -w '%{redirect_url}' -b "$work/member" -F "sectok=$token" -F id=workflow:start -F do=newlog_save -F "log_subject=$1" -F log_content=body "$base"
}
first=$(post 'First workflow post')
label='New entry number includes historical attachments'; check has 'First workflow post' "$root/data/pages/workflow/94.txt"
label='Save returns the new entry URL'; check test -n "$first"
post 'Parallel workflow A' > "$work/a" & a=$!
post 'Parallel workflow B' > "$work/b" & b=$!
wait "$a"
wait "$b"
label='Parallel posts retain both entries'; check test "$(grep -l '^Subject: Parallel workflow' "$root"/data/pages/workflow/*.txt | wc -l)" -eq 2

# Use two independent drafts by the same operator with the same attachment name.
for i in 1 2; do
    printf 'ROOT fixture %d' "$i" > "$work/$i.root"
    curl -fsS -b "$work/member" -F do=upload_root_temp -F ns=workflow -F "sectok=$token" -F "root_file=@$work/$i.root;filename=run.root" "$base" > "$work/$i.json"
done
for i in 1 2; do
    temp=$(php -r '$r=json_decode(file_get_contents($argv[1]), true); if (empty($r["success"])) exit(1); echo $r["temp_name"];' "$work/$i.json")
    label="Draft $i retains its attachment"; check cmp "$work/$i.root" "$root/data/media/workflow/$temp"
    curl -fsS -o /dev/null -b "$work/member" -F do=attach_save -F id=workflow:94 -F real_id=workflow:94 -F "sectok=$token" -F "log_images[]=@$work/$i.root;filename=run.root" "$base"
done
label='Adding two attachments preserves both original files'; check test "$(find "$root/data/media/workflow" -name '94_*_run.root' | wc -l)" -eq 2
for i in 1 2; do
    label="Saved attachment $i retains its contents"; check grep -lFxq "ROOT fixture $i" "$root"/data/media/workflow/94_*_run.root
done

# The CLI and the web form must allocate from the same sequence.
post 'Web handover' > "$work/web" & web=$!
ELOG_URL=http://127.0.0.1 ELOG_AUTH=basic ELOG_USER=e2e_member ELOG_PASS="$E2E_PW" \
    bash /tmp/elog-cli/elog_post.sh --ns workflow --type General --tags e2e --subject 'RPC handover' --body 'instrument run' > "$work/rpc" & rpc=$!
wait "$web"
wait "$rpc"
label='Web and XML-RPC both retain their simultaneous submissions'
check test "$(grep -lE '^Subject: (Web|RPC) handover$' "$root"/data/pages/workflow/*.txt | wc -l)" -eq 2

curl -fsS "$base?id=demo:3&do=export_pdf" -o "$work/entry.pdf"
label='Entry export returns a PDF'; check test "$(head -c 5 "$work/entry.pdf")" = '%PDF-'
curl -fsS "$base?id=demo:start&do=export_pdfns&book_ns=demo&book_title=Demo" -o "$work/book.pdf"
label='Logbook export returns a PDF'; check test "$(head -c 5 "$work/book.pdf")" = '%PDF-'

curl -fsS "$base?id=workflow:start" -o "$work/guest"
label='Guest navigation offers reading without a posting button'; check test "$(grep -c '>New Log</a>' "$work/guest" || true)" = 0
curl -fsS -c "$work/pending" -o /dev/null -d do=login -d id=start -d u=e2e_pending --data-urlencode "p=$E2E_PW" "$base"
curl -fsS -b "$work/pending" "$base?id=workflow:start" -o "$work/pending-home"
label='Pending account can log in and read the logbook'; check has 'E2E Pending' "$work/pending-home"
label='Pending account is offered no write action'; check test "$(grep -c '>New Log</a>' "$work/pending-home" || true)" = 0

curl -fsS -b "$work/member" "$base?id=workflow:94&do=reply" -o "$work/reply"
label='Reply form links to its parent'; check has 'name="log_reply_to" value="94"' "$work/reply"
cp "$root/data/pages/workflow/94.txt" "$work/original"
curl -fsS -o /dev/null -b "$work/member" -F "sectok=$token" -F do=newlog_save -F id=workflow:94 -F log_reply_to=94 -F 'log_subject=Follow-up correction' -F log_content=correction "$base"
curl -fsS "$base?id=workflow:94" -o "$work/thread"
label='Parent view links to the correction'; check has 'Follow-up correction' "$work/thread"
label='Thread context appears above the entry title'
check php -r '$html=file_get_contents($argv[1]); $thread=strpos($html, "thread-context-card"); $title=strpos($html, "<header class=\"entry-title\">"); exit($thread !== false && $title !== false && $thread < $title ? 0 : 1);' "$work/thread"
label='Readers can copy the entry number and use one print action'
check php -r '$html=file_get_contents($argv[1]); exit(str_contains($html, "Copy URL for entry #94") && substr_count($html, ">Print / PDF</a>") === 1 && !str_contains($html, ">Entry PDF</a>") && !str_contains($html, "Manage entry") ? 0 : 1);' "$work/thread"
label='Correction leaves the original text untouched'; check cmp "$work/original" "$root/data/pages/workflow/94.txt"

# Two stored files may have the same original basename. Never pick a plot arbitrarily.
printf 'Type: General\nRootPlots: run.root:canvas\nSubject: Recorded plot\n====== Recorded plot ======\n' > "$root/data/pages/workflow/80.txt"
touch "$root/data/media/workflow/80_100_0_run.root" "$root/data/media/workflow/80_120_0_run.root"
curl -fsS "$base?id=workflow:start&do=rootplots" -o "$work/plots"
label='Ambiguous ROOT plot displays the choice of downloads'; check has 'Several attachments have this filename' "$work/plots"
label='First original ROOT file is linked'; check has '80_100_0_run.root' "$work/plots"
label='Second original ROOT file is linked'; check has '80_120_0_run.root' "$work/plots"
