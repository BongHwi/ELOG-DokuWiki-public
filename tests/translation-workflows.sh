#!/usr/bin/env bash
# Runs against the disposable wiki created by run-e2e.sh.
set -euo pipefail
base=http://127.0.0.1/doku.php
root=/var/www/html
work=$(mktemp -d)
book=translationcheck
provider_port=18765
provider_pid=''
mkdir -p "$root/data/pages/$book" "$root/data/media/$book"
cp "$root/conf/acl.auth.php" "$work/acl"
cp "$root/conf/elogtranslate.php" "$work/elogtranslate.php" 2>/dev/null || true
cleanup() {
    if [[ -n $provider_pid ]]; then kill "$provider_pid" 2>/dev/null || true; fi
    cp "$work/acl" "$root/conf/acl.auth.php"
    if [[ -f $work/elogtranslate.php ]]; then cp "$work/elogtranslate.php" "$root/conf/elogtranslate.php"; else rm -f "$root/conf/elogtranslate.php"; fi
    rm -rf "$root/data/pages/$book" "$root/data/media/$book" "$root/data/meta/$book" "$root/data/attic/$book"
    rm -f "$root/data/pages/private/701.txt"
    rm -rf "$root/data/meta/private/701" "$root/data/attic/private/701"
    rm -f "$root/data/meta/elogtranslate.sqlite3" "$root/data/meta/elogtranslate.sqlite3-wal" "$root/data/meta/elogtranslate.sqlite3-shm"
    rm -rf "$work"
}
trap cleanup EXIT
check() {
    if "$@"; then echo "[PASS] $label"; else echo "[FAIL] $label"; exit 1; fi
}
has() { grep -Fq -- "$1" "$2"; }
lacks() { ! grep -Fq -- "$1" "$2"; }
stored_translation_views() {
    curl -fsS -b "$work/admin" "$base?id=start&do=admin&page=elogtranslate&usage_book=$book&translation_csv=1" \
        | php -r '
            $stream = fopen("php://stdin", "r");
            $headers = fgetcsv($stream);
            if (!$headers) exit(1);
            $headers[0] = preg_replace("/^\\xEF\\xBB\\xBF/", "", $headers[0]);
            $entryIndex = array_search("Entry", $headers, true);
            $viewsIndex = array_search("Stored views", $headers, true);
            if ($entryIndex === false || $viewsIndex === false) exit(1);
            $total = 0;
            while (($row = fgetcsv($stream)) !== false) {
                if (str_starts_with($row[$entryIndex] ?? "", "translationcheck:")) {
                    $total += (int)($row[$viewsIndex] ?? 0);
                }
            }
            echo $total;
        '
}
login_reader() {
    local jar=$1
    curl -fsS -c "$jar" --data-urlencode do=login --data-urlencode id=start \
        --data-urlencode u=e2e_member --data-urlencode "p=$E2E_PW" "$base" > /dev/null
}
check_code_command() {
    php -r '
        $html = file_get_contents($argv[1]);
        if (!preg_match("~<pre\\b[^>]*>(.*?)</pre>~s", $html, $match)) exit(1);
        $text = html_entity_decode(strip_tags($match[1]), ENT_QUOTES | ENT_HTML5, "UTF-8");
        exit(strpos($text, "root -l 2048.root") === false ? 1 : 0);
    ' "$1"
}

# The local OpenAI-compatible endpoint returns deterministic structured output.
cat > "$work/provider.php" <<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $path === '/language/translate/v2') {
    $request = json_decode(file_get_contents('php://input'), true);
    if (!is_array($request) || ($request['target'] ?? '') !== 'ko' || ($request['format'] ?? '') !== 'text'
        || ($request['model'] ?? '') !== 'nmt' || !is_array($request['q'] ?? null)) {
        http_response_code(400);
        echo json_encode(['error' => 'Expected Google NMT request']);
        exit;
    }
    $characters = array_sum(array_map(static fn ($part) => mb_strlen((string)$part, 'UTF-8'), $request['q']));
    file_put_contents(__DIR__ . '/google-calls', $characters . "\n", FILE_APPEND | LOCK_EX);
    $callNumber = count(file(__DIR__ . '/google-calls', FILE_IGNORE_NEW_LINES));
    $translated = array_map(static fn ($part) => 'KO-G' . $callNumber . ' ' . $part, $request['q']);
    header('Content-Type: application/json');
    echo json_encode(['data' => ['translations' => array_map(
        static fn ($part) => ['translatedText' => $part], $translated
    )]], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'GET' && is_string($path) && str_ends_with($path, '/models')) {
    header('Content-Type: application/json');
    echo json_encode(['data' => [['id' => 'test-model'], ['id' => 'registered-model'], ['id' => 'updated-model']]]);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !is_string($path) || !str_ends_with($path, '/chat/completions')) {
    echo 'ready';
    exit;
}
$request = json_decode(file_get_contents('php://input'), true);
if (($request['model'] ?? '') === 'failing-model') {
    http_response_code(503);
    echo json_encode(['error' => ['message' => 'Simulated upstream outage']]);
    exit;
}
if (($request['model'] ?? '') === 'registered-model'
    && (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer e2e-openai-registration-secret'
        || ($request['reasoning_effort'] ?? '') !== 'none')) {
    http_response_code(401);
    exit;
}
file_put_contents(__DIR__ . '/provider-calls', "call\n", FILE_APPEND | LOCK_EX);
$callNumber = count(file(__DIR__ . '/provider-calls', FILE_IGNORE_NEW_LINES));
$messages = $request['messages'] ?? [];
$content = '';
foreach ($messages as $message) {
    if (($message['role'] ?? '') === 'user') $content = (string)($message['content'] ?? '');
}
$payload = json_decode($content, true);
if (!is_array($payload) || !isset($payload['language'], $payload['title'], $payload['body']) || !is_array($payload['body'])) {
    http_response_code(400);
    echo json_encode(['error' => ['message' => 'Expected structured translation input']]);
    exit;
}
$prefix = ['한국어' => 'KO ', 'English' => 'EN ', '日本語' => 'JA '][$payload['language']] ?? 'XX ';
$result = ['title' => $prefix . '[' . $callNumber . '] ' . $payload['title'], 'body' => []];
foreach ($payload['body'] as $part) {
    if (!is_string($part)) {
        $result['body'][] = $part;
        continue;
    }
    // Exercise marker reordering on body segments that contain two markers.
    if (preg_match_all('/__ELOG_[0-9]+__/', $part, $m) && count($m[0]) >= 2) {
        $first = $m[0][0];
        $second = $m[0][1];
        $reordered = str_replace([$first, $second], ['__TMP__', $first], $part);
        $reordered = str_replace('__TMP__', $second, $reordered);
        $result['body'][] = $prefix . $reordered;
    } else {
        $result['body'][] = $prefix . $part;
    }
}
$encoded = json_encode($result, JSON_UNESCAPED_UNICODE);
// Return fenced JSON on every odd call >= 3 to verify markdown fence stripping.
if ($callNumber >= 3 && $callNumber % 2 === 1) {
    $encoded = "```json\n" . $encoded . "\n```";
}
$response = ['choices' => [['message' => ['content' => $encoded]]]];
if ($callNumber !== 4) $response['usage'] = ['prompt_tokens' => 17, 'completion_tokens' => 11];
header('Content-Type: application/json');
echo json_encode($response);
PHP
php -S "127.0.0.1:$provider_port" "$work/provider.php" > "$work/provider.log" 2>&1 &
provider_pid=$!
for _ in $(seq 1 30); do
    if curl -fsS -o /dev/null "http://127.0.0.1:$provider_port/" 2>/dev/null; then break; fi
    sleep 0.1
done
cat > "$root/conf/elogtranslate.php" <<PHP
<?php
return [
    'local' => ['url' => 'http://127.0.0.1:$provider_port/v1', 'model' => 'test-model', 'role' => 'primary', 'books' => ['$book', 'private']],
    'comparison' => ['url' => 'http://127.0.0.1:$provider_port/v1', 'model' => 'alternate-model', 'books' => ['$book']],
    'paid-google' => [
        'type' => 'google',
        'url' => 'http://127.0.0.1:$provider_port/language/translate/v2',
        'model' => 'nmt',
        'books' => ['$book'],
        'character_usd_per_million' => '10.000000',
        'monthly_limit_usd' => '0.002220',
    ],
    'paid-unused' => [
        'type' => 'google',
        'url' => 'http://127.0.0.1:$provider_port/language/translate/v2',
        'model' => 'nmt',
        'books' => ['$book'],
        'character_usd_per_million' => '10.000000',
        'monthly_limit_usd' => '1.000000',
    ],
];
PHP
printf '%s\t@member\t8\n' "$book:*" >> "$root/conf/acl.auth.php"
printf '====== Translation Check ======\n' > "$root/data/pages/$book/start.txt"
cat > "$root/data/pages/$book/501.txt" <<'ENTRY'
Type: General
Category: Test
Author: Translation Tester
Subject: Translation Alpha
====== Translation Alpha ======

First section references ROOT object /run/physics/hPt.

See [[translationcheck:502|associated entry]].

Run 2048 reached 3.5 GeV using ROOT file 2048.root. See [[https://example.org/run/2048|run page]].

<code bash>
root -l 2048.root
</code>

  * A second body line with ordinary text.
ENTRY
cat > "$root/data/pages/$book/502.txt" <<'ENTRY'
Type: General
Category: Test
Author: Translation Tester
Subject: 夜間運転記録
====== 夜間運転記録 ======

夜間運転の記録です。
ENTRY
cat > "$root/data/pages/$book/503.txt" <<'ENTRY'
Type: General
Category: Test
Author: Translation Tester
Subject: Translation Missing
====== Translation Missing ======

This entry has no stored translation.
ENTRY
chown -R www-data:www-data "$root/data/pages/$book" "$root/data/media/$book"

curl -fsS -c "$work/admin" --data-urlencode do=login --data-urlencode id=start --data-urlencode u=e2e_admin --data-urlencode "p=$E2E_PW" "$base" > /dev/null
curl -fsS -b "$work/admin" "$base?id=$book:501&do=admin&page=elogtranslate&entry=$book:501" > "$work/admin-page"
token=$(grep -o 'name="sectok" value="[^"]*"' "$work/admin-page" | head -1 | cut -d'"' -f4)
source_hash=$(grep -o 'name="source_hash" value="[^"]*"' "$work/admin-page" | head -1 | cut -d'"' -f4)
request_key=$(grep -o 'name="request_key" value="[^"]*"' "$work/admin-page" | head -1 | cut -d'"' -f4)
label='Administrator has a translation page and current source hash'; check test -n "$token" -a -n "$source_hash" -a -n "$request_key"

generate() {
    curl -fsS -b "$work/admin" --data-urlencode do=admin --data-urlencode page=elogtranslate \
        --data-urlencode "entry=$book:501" --data-urlencode "sectok=$token" \
        --data-urlencode operation=generate --data-urlencode language=ko \
        --data-urlencode profile=local --data-urlencode "request_key=$request_key" \
        --data-urlencode "source_hash=$source_hash" "$base" > "$work/generate"
}
generate
generate
label='Repeating the same generation request only calls the provider once'; check test "$(wc -l < "$work/provider-calls" | tr -d ' ')" -eq 1
curl -fsS -b "$work/admin" "$base?id=$book:501&do=admin&page=elogtranslate&entry=$book:501" > "$work/candidates"
candidate=$(grep -o 'name="candidate" value="[^"]*"' "$work/candidates" | head -1 | cut -d'"' -f4)
label='Generated candidate is available to administrators'; check test -n "$candidate"
label='Candidate view keeps the original and translated subject visible'; check has 'Translation Alpha' "$work/candidates"; check has 'KO [1] Translation Alpha' "$work/candidates"

curl -fsS -c "$work/member" --data-urlencode do=login --data-urlencode id=start --data-urlencode u=e2e_member --data-urlencode "p=$E2E_PW" "$base" > /dev/null
curl -fsS -b "$work/member" -c "$work/member" "$base?id=$book:501&do=admin&page=elogtranslate&entry=$book:501" > "$work/member-admin-page"
label='Ordinary member cannot access translation management'; check lacks 'name="operation" value="generate"' "$work/member-admin-page"
curl -fsS -b "$work/member" -c "$work/member" "$base?id=$book:501&elog_lang=ko" > "$work/member-before-publish"
label='Unpublished candidate is hidden from readers'; check lacks 'KO [1] Translation Alpha' "$work/member-before-publish"
curl -fsS -b "$work/member" -c "$work/member" "$base?id=$book:start&do=newlog" > "$work/member-form"
member_token=$(grep -o 'name="sectok" value="[^"]*"' "$work/member-form" | head -1 | cut -d'"' -f4)
curl -fsS -b "$work/member" --data-urlencode do=admin --data-urlencode page=elogtranslate \
    --data-urlencode "entry=$book:501" --data-urlencode "sectok=$member_token" \
    --data-urlencode operation=generate --data-urlencode language=ko \
    --data-urlencode profile=local --data-urlencode request_key=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa \
    --data-urlencode "source_hash=$source_hash" "$base" > "$work/member-generate"
label='Member generation POST is rejected before provider use'; check test "$(wc -l < "$work/provider-calls" | tr -d ' ')" -eq 1
curl -fsS -b "$work/member" --data-urlencode do=admin --data-urlencode page=elogtranslate \
    --data-urlencode "entry=$book:501" --data-urlencode "sectok=$member_token" \
    --data-urlencode operation=publish --data-urlencode language=ko \
    --data-urlencode "candidate=$candidate" --data-urlencode "source_hash=$source_hash" "$base" > "$work/member-publish"
curl -fsS -b "$work/member" -c "$work/member" "$base?id=$book:501&elog_lang=ko" > "$work/member-after-forgery"
label='Member publish POST cannot expose a candidate'; check lacks 'KO [1] Translation Alpha' "$work/member-after-forgery"

curl -fsS -b "$work/admin" --data-urlencode do=admin --data-urlencode page=elogtranslate \
    --data-urlencode "entry=$book:501" --data-urlencode "sectok=$token" \
    --data-urlencode operation=publish --data-urlencode language=ko \
    --data-urlencode "candidate=$candidate" --data-urlencode "source_hash=$source_hash" "$base" > "$work/publish-1"

# Generate a comparison candidate after publishing the first one.
request_key=$(php -r 'echo bin2hex(random_bytes(16));')
curl -fsS -b "$work/admin" "$base?id=$book:501&do=admin&page=elogtranslate&entry=$book:501" > "$work/admin-page-2"
source_hash=$(grep -o 'name="source_hash" value="[^"]*"' "$work/admin-page-2" | head -1 | cut -d'"' -f4)
curl -fsS -b "$work/admin" --data-urlencode do=admin --data-urlencode page=elogtranslate \
    --data-urlencode "entry=$book:501" --data-urlencode "sectok=$token" \
    --data-urlencode operation=generate --data-urlencode language=ko \
    --data-urlencode profile=comparison --data-urlencode "request_key=$request_key" \
    --data-urlencode "source_hash=$source_hash" "$base" > /dev/null
label='A second comparison candidate is generated'; check test "$(wc -l < "$work/provider-calls" | tr -d ' ')" -eq 2
curl -fsS -b "$work/admin" "$base?id=$book:501&do=admin&page=elogtranslate&entry=$book:501" > "$work/candidates-2"
candidate2=$(grep -o 'name="candidate" value="[^"]*"' "$work/candidates-2" | head -1 | cut -d'"' -f4)
label='Two candidates can be compared'; check test -n "$candidate2" -a "$candidate2" != "$candidate"
label='Comparison candidate has distinct content'; check has 'KO [2] Translation Alpha' "$work/candidates-2"
curl -fsS -b "$work/member" -c "$work/member" "$base?id=$book:501&elog_lang=ko" > "$work/member-ko"
label='Generating a comparison candidate leaves the existing default visible to the reader'
check has 'KO [1] Translation Alpha' "$work/member-ko"
check lacks 'KO [2] Translation Alpha' "$work/member-ko"
label='Translated entry title has a translated label'; check has 'class="entry-translation-label" lang="ko">번역됨' "$work/member-ko"
label='ROOT object path survives translated rendering'; check has '/run/physics/hPt' "$work/member-ko"
label='Measurements and ROOT filenames retain their exact values'; check has '2048' "$work/member-ko"; check has '3.5 GeV' "$work/member-ko"; check has '2048.root' "$work/member-ko"
label='External link destination remains intact'; check has 'href="https://example.org/run/2048"' "$work/member-ko"
label='Original code block remains rendered'; check has '<pre' "$work/member-ko"; check_code_command "$work/member-ko"

# Generate a paid second-service candidate while the OpenAI translation is
# already the default, then prove quota enforcement precedes provider use.
curl -fsS -b "$work/admin" "$base?id=$book:501&do=admin&page=elogtranslate&entry=$book:501" > "$work/google-admin"
google_token=$(grep -o 'name="sectok" value="[^"]*"' "$work/google-admin" | head -1 | cut -d'"' -f4)
google_hash=$(grep -o 'name="source_hash" value="[^"]*"' "$work/google-admin" | head -1 | cut -d'"' -f4)
google_key=$(grep -o 'name="request_key" value="[^"]*"' "$work/google-admin" | head -1 | cut -d'"' -f4)
label='Paid Google profile is authorized for this logbook'; check has 'paid-google' "$work/google-admin"
curl -fsS -b "$work/admin" --data-urlencode do=admin --data-urlencode page=elogtranslate \
    --data-urlencode "entry=$book:501" --data-urlencode "sectok=$google_token" \
    --data-urlencode operation=generate --data-urlencode language=ko \
    --data-urlencode profile=paid-google --data-urlencode "request_key=$google_key" \
    --data-urlencode "source_hash=$google_hash" "$base" > "$work/google-generate"
label='Google NMT receives source characters and returns a candidate'; check test "$(wc -l < "$work/google-calls" | tr -d ' ')" -eq 1
google_chars=$(head -1 "$work/google-calls")
label='Google NMT billed character count is positive'; check test "$google_chars" -gt 100
curl -fsS -b "$work/admin" "$base?id=$book:501&do=admin&page=elogtranslate&entry=$book:501" > "$work/google-candidates"
google_candidate=$(grep -o 'name="candidate" value="[^"]*"' "$work/google-candidates" | head -1 | cut -d'"' -f4)
label='Google candidate remains separate beside the current default'; check test -n "$google_candidate" -a "$google_candidate" != "$candidate"
check has 'KO [1] Translation Alpha' "$work/google-candidates"
check has 'KO-G1' "$work/google-candidates"
curl -fsS -b "$work/member" -c "$work/member" "$base?id=$book:501&elog_lang=ko" > "$work/openai-default-after-google"
label='Generating a Google candidate leaves the OpenAI default published'; check has 'KO [1] Translation Alpha' "$work/openai-default-after-google"

google_retry_key=$(php -r 'echo bin2hex(random_bytes(16));')
curl -fsS -b "$work/admin" --data-urlencode do=admin --data-urlencode page=elogtranslate \
    --data-urlencode "entry=$book:501" --data-urlencode "sectok=$google_token" \
    --data-urlencode operation=generate --data-urlencode language=ko \
    --data-urlencode profile=paid-google --data-urlencode "request_key=$google_retry_key" \
    --data-urlencode "source_hash=$google_hash" "$base" > "$work/google-quota"
label='Monthly profile limit rejects another request'; check has 'The profile has reached its monthly translation limit.' "$work/google-quota"
label='A rejected quota request does not call Google'; check test "$(wc -l < "$work/google-calls" | tr -d ' ')" -eq 1

curl -fsS -b "$work/admin" "$base?id=$book:501&do=admin&page=elogtranslate&entry=$book:501&compare=$google_candidate" > "$work/compare-candidates"
label='Candidate comparison places the published and Google candidates together'
check has 'KO [1] Translation Alpha' "$work/compare-candidates"
check has 'KO-G1' "$work/compare-candidates"
check has 'Current default' "$work/compare-candidates"
check has 'Candidate' "$work/compare-candidates"

test_month=$(date -u '+%Y-%m')
curl -fsS -b "$work/admin" "$base?id=start&do=admin&page=elogtranslate&usage_month=$test_month&usage_profile=paid-google&usage_model=nmt&usage_book=$book" > "$work/filtered-usage"
label='Usage history filters by UTC month'; check has "name=\"usage_month\" value=\"$test_month\"" "$work/filtered-usage"
label='Usage history filters by profile'; check has '<option value="paid-google" selected>' "$work/filtered-usage"
label='Usage history filters by model'; check has '<option value="nmt" selected>' "$work/filtered-usage"
label='Usage history filters by logbook'; check has "<option value=\"$book\" selected>" "$work/filtered-usage"
label='Monthly usage includes Google billed characters and estimated cost'
check has '<th scope="col">Billed characters</th>' "$work/filtered-usage"
check has '<th scope="col">Estimated USD</th>' "$work/filtered-usage"
expected_google_usd=$(php -r 'echo number_format(((int)$argv[1] * 10) / 1000000, 6, ".", "");' "$google_chars")
check has "$google_chars" "$work/filtered-usage"
check has "$expected_google_usd" "$work/filtered-usage"
check has 'Limit remaining USD' "$work/filtered-usage"

curl -fsS -b "$work/admin" -D "$work/csv-headers" -o "$work/filtered.csv" \
    "$base?id=start&do=admin&page=elogtranslate&usage_month=$test_month&usage_profile=paid-google&usage_model=nmt&usage_book=$book&translation_csv=1"
label='Filtered usage download is served as CSV'; check has 'Content-Type: text/csv; charset=utf-8' "$work/csv-headers"
label='Filtered CSV contains the Google billable count and cost'; check has 'Billed characters' "$work/filtered.csv"; check has "$google_chars" "$work/filtered.csv"; check has "$expected_google_usd" "$work/filtered.csv"
label='Filtered CSV contains only the selected profile records'; check has 'paid-google' "$work/filtered.csv"; check lacks 'test-model' "$work/filtered.csv"; check lacks 'private:701' "$work/filtered.csv"

curl -fsS -b "$work/admin" "$base?id=$book:502&do=admin&page=elogtranslate&entry=$book:502" > "$work/second-entry-admin"
second_hash=$(grep -o 'name="source_hash" value="[^"]*"' "$work/second-entry-admin" | head -1 | cut -d'"' -f4)
second_key=$(grep -o 'name="request_key" value="[^"]*"' "$work/second-entry-admin" | head -1 | cut -d'"' -f4)
curl -fsS -b "$work/admin" --data-urlencode do=admin --data-urlencode page=elogtranslate \
    --data-urlencode "entry=$book:502" --data-urlencode "sectok=$token" \
    --data-urlencode operation=generate --data-urlencode language=ko \
    --data-urlencode profile=local --data-urlencode "request_key=$second_key" \
    --data-urlencode "source_hash=$second_hash" "$base" > /dev/null
curl -fsS -b "$work/admin" "$base?id=$book:502&do=admin&page=elogtranslate&entry=$book:502" > "$work/second-entry-candidates"
second_candidate=$(grep -o 'name="candidate" value="[^"]*"' "$work/second-entry-candidates" | head -1 | cut -d'"' -f4)
curl -fsS -b "$work/admin" --data-urlencode do=admin --data-urlencode page=elogtranslate \
    --data-urlencode "entry=$book:502" --data-urlencode "sectok=$token" \
    --data-urlencode operation=publish --data-urlencode language=ko \
    --data-urlencode "candidate=$second_candidate" --data-urlencode "source_hash=$second_hash" "$base" > /dev/null

# A fresh reader with a supported browser language automatically sees the stored
# translation with a clear translation banner and a one-click link to the original.
prompt_provider_calls_before=$(wc -l < "$work/provider-calls" | tr -d ' ')
login_reader "$work/locale-choice"
curl -fsS -H 'Accept-Language: ja;q=0.9,ko-KR;q=1' -b "$work/locale-choice" \
    -c "$work/locale-choice" "$base?id=$book:501" > "$work/locale-ko-auto"
label='Fresh Korean-preferring reader automatically sees the published Korean translation'; check has 'KO [1] Translation Alpha' "$work/locale-ko-auto"
label='Translation banner clearly labels the translated view with a View Original link'; check has 'class="entry-translation-banner"' "$work/locale-ko-auto"; check has '한국어로 번역된 글입니다.' "$work/locale-ko-auto"; check has 'elog_lang=original' "$work/locale-ko-auto"
label='Fresh reader has no language-choice cookie before explicitly choosing'; check lacks 'elog_lang' "$work/locale-choice"
curl -fsS -H 'Accept-Language: ko-KR' -b "$work/locale-choice" -c "$work/locale-choice" \
    "$base?id=$book:503" > "$work/locale-missing-auto"
label='Untranslated entry renders auto-translate banner for signed-in reader without calling provider on GET'; check has 'id="elog-auto-translate-form"' "$work/locale-missing-auto"
curl -fsS -H 'Accept-Language: ko-KR;q=0, fr;q=1' -b "$work/locale-choice" -c "$work/locale-choice" \
    "$base?id=$book:501" > "$work/locale-zero-offer"
label='A q=0 language preference stays on original'; check has 'First section references ROOT object' "$work/locale-zero-offer"; check lacks 'KO [1] Translation Alpha' "$work/locale-zero-offer"
curl -fsS -H 'Accept-Language: fr-FR, de;q=0.8' -b "$work/locale-choice" -c "$work/locale-choice" \
    "$base?id=$book:501" > "$work/locale-unsupported-offer"
label='Unsupported browser languages stay on original'; check has 'First section references ROOT object' "$work/locale-unsupported-offer"; check lacks 'KO [1] Translation Alpha' "$work/locale-unsupported-offer"
label='GET requests never call a translation provider directly'; check test "$(wc -l < "$work/provider-calls" | tr -d ' ')" -eq "$prompt_provider_calls_before"

# Choosing original or a specific language persists in the reader cookie across entries.
curl -fsS -H 'Accept-Language: ko-KR' -b "$work/locale-choice" -c "$work/locale-choice" \
    "$base?id=$book:501&elog_lang=original" > "$work/locale-original-choice"
label='Choosing original displays the source and hides the translation banner'; check has 'First section references ROOT object' "$work/locale-original-choice"; check has 'id="elog-translation-banner" role="status" lang="ko" hidden' "$work/locale-original-choice"
label='Choosing original persists in the cookie'; check has $'\telog_lang\toriginal' "$work/locale-choice"
curl -fsS -H 'Accept-Language: ko-KR' -b "$work/locale-choice" -c "$work/locale-choice" \
    "$base?id=$book:502" > "$work/locale-original-next"
label='Original preference persists to another eligible entry'; check has '夜間運転の記録です。' "$work/locale-original-next"; check lacks 'KO [3] 夜間運転記録' "$work/locale-original-next"

login_reader "$work/locale-korean"
curl -fsS -H 'Accept-Language: ko-KR' -b "$work/locale-korean" -c "$work/locale-korean" \
    "$base?id=$book:501&elog_lang=ko" > "$work/locale-korean-selected"
label='Choosing Korean displays translated content and Korean badge'; check has 'KO [1] Translation Alpha' "$work/locale-korean-selected"; check has 'class="entry-translation-label" lang="ko">번역됨' "$work/locale-korean-selected"
curl -fsS -H 'Accept-Language: ko-KR' -b "$work/locale-korean" -c "$work/locale-korean" \
    "$base?id=$book:502" > "$work/locale-korean-next"
label='Korean preference persists to another eligible entry'; check has 'KO [3] 夜間運転記録' "$work/locale-korean-next"

curl -fsS -b "$work/member" -c "$work/member" "$base?id=$book:502" > "$work/member-next"
label='Language choice persists to another entry'; check has 'KO [3] 夜間運転記録' "$work/member-next"
curl -fsS -b "$work/member" -c "$work/member" "$base?id=$book:501&elog_print=1" > "$work/member-print"
label='Print view uses the selected stored translation'; check has 'KO [1] Translation Alpha' "$work/member-print"
curl -fsS -b "$work/member" -c "$work/member" "$base?id=$book:501&elog_lang=original" > "$work/member-original"
label='Reader can return to the original language'; check has 'Translation Alpha' "$work/member-original"
label='Original entry title has no translated label'; check lacks '<span class="entry-translation-label"' "$work/member-original"

curl -fsS -b "$work/admin" --data-urlencode do=admin --data-urlencode page=elogtranslate \
    --data-urlencode "entry=$book:501" --data-urlencode "sectok=$token" \
    --data-urlencode operation=publish --data-urlencode language=ko \
    --data-urlencode "candidate=$candidate2" --data-urlencode "source_hash=$source_hash" "$base" > /dev/null
curl -fsS -b "$work/member" -c "$work/member" "$base?id=$book:501&elog_lang=ko" > "$work/member-switched"
label='Administrator can switch the active candidate'; check has 'KO [2] Translation Alpha' "$work/member-switched"
curl -fsS -b "$work/admin" --data-urlencode do=admin --data-urlencode page=elogtranslate \
    --data-urlencode "entry=$book:501" --data-urlencode "sectok=$token" \
    --data-urlencode operation=publish --data-urlencode language=ko \
    --data-urlencode "candidate=$candidate" --data-urlencode "source_hash=$source_hash" "$base" > /dev/null
curl -fsS -b "$work/member" -c "$work/member" "$base?id=$book:501&elog_lang=ko" > "$work/member-restored"
label='Administrator can restore a previous candidate'; check has 'KO [1] Translation Alpha' "$work/member-restored"

printf '\nSource changed after translation.\n' >> "$root/data/pages/$book/501.txt"
curl -fsS -b "$work/member" -c "$work/member" "$base?id=$book:501&elog_lang=ko" > "$work/member-stale"
label='Stale translation falls back to current source'; check has 'Source changed after translation.' "$work/member-stale"
label='Stale translation is not displayed'; check lacks 'KO [1] Translation Alpha' "$work/member-stale"
label='Stale original fallback has no translated label'; check lacks '<span class="entry-translation-label"' "$work/member-stale"
login_reader "$work/locale-stale"
curl -fsS -H 'Accept-Language: ko-KR' -b "$work/locale-stale" -c "$work/locale-stale" \
    "$base?id=$book:501" > "$work/locale-stale-offer"
label='Stale translation has no offer'; check lacks 'entry-translation-prompt' "$work/locale-stale-offer"
curl -fsS -b "$work/admin" "$base?id=$book:501&do=admin&page=elogtranslate&entry=$book:501" > "$work/admin-stale"
label='Administrator sees that a published translation needs an update'; check has 'Published translation needs an update.' "$work/admin-stale"

mkdir -p "$root/data/pages/private" "$root/data/media/private"
cat > "$root/data/pages/private/701.txt" <<'ENTRY'
Type: General
Category: Test
Author: Translation Tester
Subject: Private Translation
====== Private Translation ======

Confidential private body.
ENTRY
chown -R www-data:www-data "$root/data/pages/private"
curl -fsS -b "$work/admin" "$base?id=private:701&do=admin&page=elogtranslate&entry=private:701" > "$work/private-admin"
private_token=$(grep -o 'name="sectok" value="[^"]*"' "$work/private-admin" | head -1 | cut -d'"' -f4)
private_hash=$(grep -o 'name="source_hash" value="[^"]*"' "$work/private-admin" | head -1 | cut -d'"' -f4)
private_key=$(grep -o 'name="request_key" value="[^"]*"' "$work/private-admin" | head -1 | cut -d'"' -f4)
label='Administrator can manage a private readable entry'; check test -n "$private_token" -a -n "$private_hash" -a -n "$private_key"
curl -fsS -b "$work/admin" --data-urlencode do=admin --data-urlencode page=elogtranslate \
    --data-urlencode entry=private:701 --data-urlencode "sectok=$private_token" \
    --data-urlencode operation=generate --data-urlencode language=ko \
    --data-urlencode profile=comparison --data-urlencode "request_key=$private_key" \
    --data-urlencode "source_hash=$private_hash" "$base" > "$work/disallowed-profile"
label='A profile outside the logbook allowlist cannot call the provider'; check test "$(wc -l < "$work/provider-calls" | tr -d ' ')" -eq 3
curl -fsS -b "$work/admin" --data-urlencode do=admin --data-urlencode page=elogtranslate \
    --data-urlencode entry=private:701 --data-urlencode "sectok=$private_token" \
    --data-urlencode operation=generate --data-urlencode language=ko \
    --data-urlencode profile=local --data-urlencode "request_key=$private_key" \
    --data-urlencode "source_hash=$private_hash" "$base" > /dev/null
curl -fsS -b "$work/admin" "$base?id=private:701&do=admin&page=elogtranslate&entry=private:701" > "$work/private-candidates"
private_candidate=$(grep -o 'name="candidate" value="[^"]*"' "$work/private-candidates" | head -1 | cut -d'"' -f4)
curl -fsS -b "$work/admin" --data-urlencode do=admin --data-urlencode page=elogtranslate \
    --data-urlencode entry=private:701 --data-urlencode "sectok=$private_token" \
    --data-urlencode operation=publish --data-urlencode language=ko \
    --data-urlencode "candidate=$private_candidate" --data-urlencode "source_hash=$private_hash" "$base" > /dev/null
login_reader "$work/locale-private"
curl -fsS -H 'Accept-Language: ko-KR' -b "$work/locale-private" -c "$work/locale-private" \
    "$base?id=private:701" > "$work/locale-private-offer"
label='Unreadable private entry has no translation offer'; check lacks 'entry-translation-prompt' "$work/locale-private-offer"
check lacks 'Private Translation' "$work/locale-private-offer"
curl -fsS -b "$work/admin" "$base?id=private:701&elog_lang=ko" > "$work/private-reader-admin"
label='A reader with access sees the published private translation'; check has 'KO [4] Private Translation' "$work/private-reader-admin"
curl -fsS -b "$work/member" -c "$work/member" "$base?id=private:701&elog_lang=ko" > "$work/private-member"
label='Member cannot read private translation or source'; check lacks 'Private Translation' "$work/private-member"
curl -fsS -b "$work/member" -c "$work/member" "$base?id=private:701&do=admin&page=elogtranslate&entry=private:701" > "$work/private-member-admin"
label='Member cannot administer a private entry translation'; check lacks 'name="candidate"' "$work/private-member-admin"; check lacks 'name="operation" value="generate"' "$work/private-member-admin"

label='Reading translated entries never calls the provider'; check test "$(wc -l < "$work/provider-calls" | tr -d ' ')" -eq 4
curl -fsS -b "$work/admin" "$base?id=start&do=admin&page=elogtranslate&tab=usage" > "$work/usage"
label='Monthly usage separates services and models'; check has '<td>comparison</td><td>alternate-model</td>' "$work/usage"
check has '<td>local</td><td>test-model</td>' "$work/usage"
label='Monthly usage keeps Google characters and USD separate'; check has "<td>paid-google</td><td>nmt</td>" "$work/usage"; check has "$google_chars" "$work/usage"; check has "$expected_google_usd" "$work/usage"
label='Monthly summary reports token usage confirmation state'; check has 'Usage unconfirmed' "$work/usage"
label='Paid profiles with no attempts show their unused monthly balance'
check has '<td>paid-unused</td><td>nmt</td><td>0</td><td>0</td><td>0</td><td>0</td>' "$work/usage"
check has '<td>paid-unused</td><td>nmt</td><td>0</td>' "$work/usage"
check has '1.000000' "$work/usage"

# Admins can register an OpenAI-compatible model directly from the web UI
# (for all logbooks or specific logbooks), edit/test/delete it, and configure
# primary/fallback roles. Signed-in readers can trigger on-demand translations.
curl -fsS -b "$work/admin" "$base?id=start&do=admin&page=elogtranslate&tab=profiles" > "$work/profile-registry"
registry_token=$(grep -o 'name="sectok" value="[^"]*"' "$work/profile-registry" | head -1 | cut -d'"' -f4)
label='Administrator can open the provider profile registry'; check test -n "$registry_token"
register_profile() {
    local output=$1
    shift
    curl -fsS -b "$work/admin" --data-urlencode do=admin --data-urlencode page=elogtranslate \
        --data-urlencode tab=profiles --data-urlencode operation=register_profile \
        --data-urlencode "sectok=$registry_token" "$@" "$base" > "$output"
}
openai_secret='e2e-openai-registration-secret'
register_profile "$work/register-openai" \
    --data-urlencode profile_id=e2e-openai --data-urlencode provider_type=openai \
    --data-urlencode "profile_url=http://127.0.0.1:$provider_port/v1" \
    --data-urlencode profile_model=registered-model --data-urlencode "api_key=$openai_secret" \
    --data-urlencode "profile_books[]=$book" --data-urlencode input_usd_per_million=1.25 \
    --data-urlencode output_usd_per_million=2.50 --data-urlencode monthly_limit_usd=1
curl -fsS -b "$work/admin" "$base?id=$book:501&do=admin&page=elogtranslate&entry=$book:501" > "$work/registered-openai-page"
label='Registered model is available for its selected book'; check has '<option value="e2e-openai"' "$work/registered-openai-page"; check has 'registered-model' "$work/registered-openai-page"
label='Registered provider key is never rendered'; check lacks "$openai_secret" "$work/register-openai"; check lacks "$openai_secret" "$work/registered-openai-page"
curl -fsS -b "$work/admin" "$base?id=private:701&do=admin&page=elogtranslate&entry=private:701" > "$work/registered-openai-private"
sed -n '/name="operation" value="generate"/,/<\/form>/p' "$work/registered-openai-private" > "$work/private-generation-form"
label='Private entry generation form is available to the administrator'; check has 'Generate candidate' "$work/private-generation-form"
label='Registered model is excluded from candidate generation outside its allowlist'; check lacks '<option value="e2e-openai"' "$work/private-generation-form"

# Global profile (no books specified) applies to all logbooks including private.
register_profile "$work/register-global" \
    --data-urlencode profile_id=e2e-global --data-urlencode provider_type=openai \
    --data-urlencode "profile_url=http://127.0.0.1:$provider_port/v1" \
    --data-urlencode profile_model=test-model --data-urlencode profile_role=primary
curl -fsS -b "$work/admin" "$base?id=private:701&do=admin&page=elogtranslate&entry=private:701" > "$work/global-private-page"
label='Global profile with no book restriction applies to all logbooks'; check has '<option value="e2e-global"' "$work/global-private-page"

# Test connection action against /models endpoint.
curl -fsS -L -b "$work/admin" --data-urlencode do=admin --data-urlencode page=elogtranslate \
    --data-urlencode tab=profiles --data-urlencode operation=test_profile \
    --data-urlencode profile_id=e2e-global --data-urlencode "sectok=$registry_token" "$base" > "$work/test-global"
label='Profile connection test succeeds against /models'; check has 'Endpoint reachable' "$work/test-global"

# Edit and delete a UI-registered profile.
curl -fsS -b "$work/admin" --data-urlencode do=admin --data-urlencode page=elogtranslate \
    --data-urlencode tab=profiles --data-urlencode operation=update_profile \
    --data-urlencode profile_id=e2e-openai --data-urlencode provider_type=openai \
    --data-urlencode "profile_url=http://127.0.0.1:$provider_port/v1" \
    --data-urlencode profile_model=registered-model --data-urlencode profile_role=none \
    --data-urlencode reasoning_effort=none \
    --data-urlencode enabled=1 --data-urlencode "profile_books[]=$book" \
    --data-urlencode input_usd_per_million=1.25 --data-urlencode output_usd_per_million=2.50 \
    --data-urlencode monthly_limit_usd=1 --data-urlencode "sectok=$registry_token" "$base" > /dev/null

registered_hash=$(grep -o 'name="source_hash" value="[^"]*"' "$work/registered-openai-page" | head -1 | cut -d'"' -f4)
registered_key=$(grep -o 'name="request_key" value="[^"]*"' "$work/registered-openai-page" | head -1 | cut -d'"' -f4)
registered_token=$(grep -o 'name="sectok" value="[^"]*"' "$work/registered-openai-page" | head -1 | cut -d'"' -f4)
curl -fsS -b "$work/admin" --data-urlencode do=admin --data-urlencode page=elogtranslate \
    --data-urlencode "entry=$book:501" --data-urlencode "sectok=$registered_token" \
    --data-urlencode operation=generate --data-urlencode language=ko --data-urlencode profile=e2e-openai \
    --data-urlencode "request_key=$registered_key" --data-urlencode "source_hash=$registered_hash" "$base" > "$work/registered-generate"
label='Registered model keeps its stored API key after edit and translates'; check test "$(wc -l < "$work/provider-calls" | tr -d ' ')" -eq 5
curl -fsS -b "$work/admin" "$base?id=$book:501&do=admin&page=elogtranslate&entry=$book:501" > "$work/registered-model-candidates"
label='Registered model candidate appears after refreshing management page'; check has 'registered-model' "$work/registered-model-candidates"; check has 'KO [5] Translation Alpha' "$work/registered-model-candidates"

# Signed-in member can request an on-demand translation from the entry page.
curl -fsS -b "$work/member" -c "$work/member" "$base?id=$book:503&elog_lang=ko" > "$work/member-503-missing"
label='Signed-in member sees a Translate button on an untranslated entry'; check has 'name="elog_translate_action" value="translate"' "$work/member-503-missing"
user_tr_token=$(grep -o 'name="sectok" value="[^"]*"' "$work/member-503-missing" | head -1 | cut -d'"' -f4)
user_tr_hash=$(grep -o 'name="source_hash" value="[^"]*"' "$work/member-503-missing" | head -1 | cut -d'"' -f4)
user_tr_key=$(grep -o 'name="request_key" value="[^"]*"' "$work/member-503-missing" | head -1 | cut -d'"' -f4)
curl -fsS -L -b "$work/member" -c "$work/member" \
    --data-urlencode "id=$book:503" --data-urlencode elog_translate_action=translate \
    --data-urlencode "entry=$book:503" --data-urlencode language=ko \
    --data-urlencode "source_hash=$user_tr_hash" --data-urlencode "request_key=$user_tr_key" \
    --data-urlencode "sectok=$user_tr_token" "$base" > "$work/member-503-translated"
label='Member on-demand translation publishes and displays immediately'; check has 'KO [6] Translation Missing' "$work/member-503-translated"
label='Member on-demand translation called the provider once'; check test "$(wc -l < "$work/provider-calls" | tr -d ' ')" -eq 6

# Member cannot trigger on-demand translation on an unreadable private entry.
curl -fsS -L -b "$work/member" -c "$work/member" \
    --data-urlencode id=private:701 --data-urlencode elog_translate_action=translate \
    --data-urlencode entry=private:701 --data-urlencode language=ja \
    --data-urlencode "source_hash=$private_hash" --data-urlencode request_key=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb \
    --data-urlencode "sectok=$user_tr_token" "$base" > "$work/member-private-translate"
label='Member on-demand translation is blocked on unreadable private entries'; check test "$(wc -l < "$work/provider-calls" | tr -d ' ')" -eq 6

# Anonymous user cannot trigger on-demand translation.
curl -fsS -L --data-urlencode "id=$book:503" --data-urlencode elog_translate_action=translate \
    --data-urlencode "entry=$book:503" --data-urlencode language=ja \
    --data-urlencode "source_hash=$user_tr_hash" --data-urlencode request_key=cccccccccccccccccccccccccccccccc \
    --data-urlencode "sectok=$user_tr_token" "$base" > "$work/anon-translate"
label='Anonymous user cannot trigger on-demand translation'; check test "$(wc -l < "$work/provider-calls" | tr -d ' ')" -eq 6

# Primary failure falls back automatically to the Fallback profile.
register_profile "$work/register-failing-primary" \
    --data-urlencode profile_id=e2e-failing --data-urlencode provider_type=openai \
    --data-urlencode "profile_url=http://127.0.0.1:$provider_port/v1" \
    --data-urlencode profile_model=failing-model --data-urlencode profile_role=primary
register_profile "$work/register-fallback-openai" \
    --data-urlencode profile_id=e2e-fallback --data-urlencode provider_type=openai \
    --data-urlencode "profile_url=http://127.0.0.1:$provider_port/v1" \
    --data-urlencode profile_model=test-model --data-urlencode profile_role=fallback
curl -fsS -b "$work/member" -c "$work/member" "$base?id=$book:503&elog_lang=ja" > "$work/member-503-ja-missing"
fb_token=$(grep -o 'name="sectok" value="[^"]*"' "$work/member-503-ja-missing" | head -1 | cut -d'"' -f4)
fb_hash=$(grep -o 'name="source_hash" value="[^"]*"' "$work/member-503-ja-missing" | head -1 | cut -d'"' -f4)
fb_key=$(grep -o 'name="request_key" value="[^"]*"' "$work/member-503-ja-missing" | head -1 | cut -d'"' -f4)
curl -fsS -L -b "$work/member" -c "$work/member" \
    --data-urlencode "id=$book:503" --data-urlencode elog_translate_action=translate \
    --data-urlencode "entry=$book:503" --data-urlencode language=ja \
    --data-urlencode "source_hash=$fb_hash" --data-urlencode "request_key=$fb_key" \
    --data-urlencode "sectok=$fb_token" "$base" > "$work/member-503-ja-fallback"
label='Primary failure falls back automatically to the Fallback profile'; check has 'JA [7] Translation Missing' "$work/member-503-ja-fallback"

google_secret='e2e-google-registration-secret'
register_profile "$work/register-google" \
    --data-urlencode profile_id=e2e-google --data-urlencode provider_type=google \
    --data-urlencode "api_key=$google_secret" --data-urlencode profile_role=fallback \
    --data-urlencode character_usd_per_million=20 --data-urlencode monthly_limit_usd=5
curl -fsS -b "$work/admin" "$base?id=start&do=admin&page=elogtranslate&tab=profiles" > "$work/registered-google-list"
label='Google profile is listed with its model and never exposes its key'; check has 'e2e-google' "$work/registered-google-list"; check has 'translation.googleapis.com' "$work/registered-google-list"; check lacks "$google_secret" "$work/register-google"; check lacks "$google_secret" "$work/registered-google-list"
label='Google registration does not make an external translation request'; check test "$(wc -l < "$work/google-calls" | tr -d ' ')" -eq 1

# Delete a UI-registered profile.
curl -fsS -b "$work/admin" --data-urlencode do=admin --data-urlencode page=elogtranslate \
    --data-urlencode tab=profiles --data-urlencode operation=delete_profile \
    --data-urlencode profile_id=e2e-failing --data-urlencode "sectok=$registry_token" "$base" > /dev/null
curl -fsS -b "$work/admin" "$base?id=start&do=admin&page=elogtranslate&tab=profiles" > "$work/after-delete"
label='Deleted profile is removed from the registry'; check lacks 'e2e-failing' "$work/after-delete"

register_profile "$work/register-invalid-url" \
    --data-urlencode profile_id=e2e-bad-url --data-urlencode provider_type=openai \
    --data-urlencode profile_url=ftp://invalid.example/v1 \
    --data-urlencode profile_model=bad --data-urlencode api_key=unused
curl -fsS -b "$work/admin" "$base?id=start&do=admin&page=elogtranslate&tab=profiles" > "$work/after-invalid-url"
label='Non-http(s) endpoint URL is rejected'; check lacks 'e2e-bad-url' "$work/after-invalid-url"

curl -fsS -b "$work/admin" --data-urlencode do=admin --data-urlencode page=elogtranslate \
    --data-urlencode tab=profiles --data-urlencode operation=register_profile --data-urlencode sectok=stale-token \
    --data-urlencode profile_id=e2e-stale --data-urlencode provider_type=openai \
    --data-urlencode "profile_url=http://127.0.0.1:$provider_port/v1" \
    --data-urlencode profile_model=stale --data-urlencode api_key=unused "$base" > "$work/register-stale-token"
curl -fsS -b "$work/admin" "$base?id=start&do=admin&page=elogtranslate&tab=profiles" > "$work/after-stale-token"
label='Stale CSRF token cannot register a profile'; check lacks 'e2e-stale' "$work/after-stale-token"

register_profile "$work/register-duplicate" \
    --data-urlencode profile_id=e2e-openai --data-urlencode provider_type=openai \
    --data-urlencode "profile_url=http://127.0.0.1:$provider_port/v1" \
    --data-urlencode profile_model=duplicate --data-urlencode api_key=unused
curl -fsS -b "$work/admin" "$base?id=$book:501&do=admin&page=elogtranslate&entry=$book:501" > "$work/after-duplicate"
label='Duplicate profile id cannot replace a registered model'; check has 'registered-model' "$work/after-duplicate"; check lacks 'duplicate' "$work/after-duplicate"
curl -fsS -b "$work/member" --data-urlencode do=admin --data-urlencode page=elogtranslate \
    --data-urlencode tab=profiles --data-urlencode operation=register_profile --data-urlencode "sectok=$member_token" \
    --data-urlencode profile_id=e2e-member --data-urlencode provider_type=openai \
    --data-urlencode "profile_url=http://127.0.0.1:$provider_port/v1" \
    --data-urlencode profile_model=member --data-urlencode api_key=unused "$base" > "$work/register-member"
curl -fsS -b "$work/admin" "$base?id=start&do=admin&page=elogtranslate&tab=profiles" > "$work/after-member-registration"
label='Non-admin cannot register a profile'; check lacks 'e2e-member' "$work/after-member-registration"
# Operations policy: admin can disable member on-demand translation (kill switch)
# and enforce per-user rate limits.
curl -fsS -b "$work/admin" --data-urlencode do=admin --data-urlencode page=elogtranslate \
    --data-urlencode tab=profiles --data-urlencode operation=save_policy \
    --data-urlencode "sectok=$registry_token" \
    --data-urlencode user_hourly_limit=1 --data-urlencode user_daily_limit=60 \
    --data-urlencode global_rpm_limit=10 --data-urlencode global_max_pending=2 "$base" > /dev/null
calls_before_pause=$(wc -l < "$work/provider-calls" | tr -d ' ')
curl -sS -b "$work/member" --data-urlencode "id=$book:502" --data-urlencode elog_translate_action=translate \
    --data-urlencode elog_ajax=1 --data-urlencode "entry=$book:502" --data-urlencode language=en \
    --data-urlencode "source_hash=$second_hash" --data-urlencode request_key=dddddddddddddddddddddddddddddddd \
    --data-urlencode "sectok=$user_tr_token" "$base" > "$work/paused-ajax"
label='Admin emergency pause blocks member translation requests'; check has 'restricted to administrators' "$work/paused-ajax"
label='Blocked paused request does not call provider'; check test "$(wc -l < "$work/provider-calls" | tr -d ' ')" -eq "$calls_before_pause"

# Re-enable member translation with hourly limit = 1 (member already made >=1 request this hour).
curl -fsS -b "$work/admin" --data-urlencode do=admin --data-urlencode page=elogtranslate \
    --data-urlencode tab=profiles --data-urlencode operation=save_policy \
    --data-urlencode "sectok=$registry_token" --data-urlencode allow_user_translate=1 \
    --data-urlencode auto_translate=1 --data-urlencode user_hourly_limit=1 \
    --data-urlencode user_daily_limit=60 --data-urlencode global_rpm_limit=10 \
    --data-urlencode global_max_pending=2 "$base" > /dev/null
curl -sS -b "$work/member" --data-urlencode "id=$book:502" --data-urlencode elog_translate_action=translate \
    --data-urlencode elog_ajax=1 --data-urlencode "entry=$book:502" --data-urlencode language=en \
    --data-urlencode "source_hash=$second_hash" --data-urlencode request_key=eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee \
    --data-urlencode "sectok=$user_tr_token" "$base" > "$work/ratelimit-ajax"
label='Per-user hourly rate limit blocks excess member requests'; check has 'Hourly translation limit' "$work/ratelimit-ajax"
label='Rate-limited request does not call provider'; check test "$(wc -l < "$work/provider-calls" | tr -d ' ')" -eq "$calls_before_pause"

echo '[PASS] Translation workflow completed'
