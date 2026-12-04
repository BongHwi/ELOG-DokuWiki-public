#!/usr/bin/env bash
# Runs after logbook-workflows.sh in the disposable instance.
set -euo pipefail
base=http://127.0.0.1/doku.php
root=/var/www/html
fixture="$root/data/media/demo/3_0_0_qa_hist_example.root"
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
check() { if "$@"; then echo "[PASS] $label"; else echo "[FAIL] $label"; exit 1; fi; }
has() { grep -Fq -- "$1" "$2"; }
curl -fsS -c "$work/admin" --data-urlencode do=login --data-urlencode id=start --data-urlencode u=e2e_admin --data-urlencode "p=$E2E_PW" "$base" > /dev/null
curl -fsS -b "$work/admin" "$base?id=workflow:start&do=newlog" > "$work/form"
token=$(sed -n 's/.*name="sectok" value="\([^"]*\)".*/\1/p' "$work/form" | head -1)
label='New ROOT entry has a form token'; check test -n "$token"

# The first two files have the same original filename. The third remains a draft,
# so its reference exercises the missing-finalization display without deleting data.
for i in 1 2 3; do
    curl -fsS -b "$work/admin" -F do=upload_root_temp -F ns=workflow -F "sectok=$token" \
        -F "root_file=@$fixture;filename=\"instrument,1.root\"" "$base" > "$work/$i.json"
    php -r '$r=json_decode(file_get_contents($argv[1]),true); if (empty($r["success"]) || empty($r["suffix"]) || empty($r["temp_name"])) exit(1);' "$work/$i.json"
done
suffix1=$(php -r 'echo json_decode(file_get_contents($argv[1]),true)["suffix"];' "$work/1.json")
suffix2=$(php -r 'echo json_decode(file_get_contents($argv[1]),true)["suffix"];' "$work/2.json")
suffix3=$(php -r 'echo json_decode(file_get_contents($argv[1]),true)["suffix"];' "$work/3.json")
temp1=$(php -r 'echo json_decode(file_get_contents($argv[1]),true)["temp_name"];' "$work/1.json")
temp2=$(php -r 'echo json_decode(file_get_contents($argv[1]),true)["temp_name"];' "$work/2.json")
label='Same-name uploads have distinct identities'; check test "$suffix1" != "$suffix2"
label='Same-name uploads have distinct temporary names'; check test "$temp1" != "$temp2"
path='dir/a,b:c;1'
plots=$(php -r 'echo "json:".json_encode([["suffix"=>$argv[1],"path"=>$argv[4]],["suffix"=>$argv[2],"path"=>$argv[4]],["suffix"=>$argv[3],"path"=>"missing/plot"]], JSON_UNESCAPED_SLASHES);' "$suffix1" "$suffix2" "$suffix3" "$path")
location=$(curl -fsS -o /dev/null -w '%{redirect_url}' -b "$work/admin" -F do=newlog_save -F id=workflow:start \
    -F "sectok=$token" -F 'log_subject=ROOT reference workflow' -F 'log_content=ROOT reference body' \
    -F "root_temp_files=$temp1,$temp2" --form-string "root_plots=$plots" "$base")
entry=$(php -r 'parse_str(parse_url($argv[1],PHP_URL_QUERY) ?: "",$q); echo $q["id"] ?? "";' "$location")
label='Saving creates a numbered entry'; check sh -c 'case "$1" in workflow:[0-9]*) exit 0;; *) exit 1;; esac' _ "$entry"
number=${entry##*:}
for suffix in "$suffix1" "$suffix2"; do
    label='Final attachment preserves the uploaded ROOT bytes'; check cmp "$fixture" "$root/data/media/workflow/${number}_${suffix}"
done

# Inspect only plot div attributes, never ordinary attachment download links.
check_plot_attributes() {
    php -r '
        $html=file_get_contents($argv[1]);
        preg_match_all("~data-elog-root-url=\"([^\"]*)\"\\s+data-elog-root-path=\"([^\"]*)\"~",$html,$found,PREG_SET_ORDER);
        $matched=[];
        foreach ($found as $tag) {
            $url=rawurldecode(html_entity_decode($tag[1],ENT_QUOTES|ENT_HTML5,"UTF-8"));
            $path=html_entity_decode($tag[2],ENT_QUOTES|ENT_HTML5,"UTF-8");
            if ($path !== $argv[4]) continue;
            foreach ([$argv[2],$argv[3]] as $name) {
                if (preg_match("~(?:^|[:/])".preg_quote($name,"~")."(?:$|[&?])~",$url)) $matched[]=$name;
            }
        }
        sort($matched); $expected=[$argv[2],$argv[3]]; sort($expected);
        exit($matched === $expected ? 0 : 1);
    ' "$1" "${number}_${suffix1}" "${number}_${suffix2}" "$path"
}
curl -fsS -b "$work/admin" "$base?id=$entry" > "$work/entry"
label='Plot attributes select the two exact files and preserve punctuation'; check check_plot_attributes "$work/entry"
label='An unfinalized attachment is reported as missing'; check has 'The ROOT file for this plot was not found.' "$work/entry"
label='Only finalized references produce plot targets'; check test "$(grep -o 'data-elog-root-url=' "$work/entry" | wc -l | tr -d ' ')" -eq 2
label='Detail renders each selected plot as a ROOT plot section'; check test "$(grep -o '<h2>ROOT plot</h2>' "$work/entry" | wc -l | tr -d ' ')" -eq 2
label='Selected ROOT files do not also appear as ordinary attachments'; check sh -c '! grep -q "<h2>Attachment</h2>" "$1"' _ "$work/entry"
label='Each selected plot offers enlargement'; check test "$(grep -o 'class="elog-plot-enlarge"' "$work/entry" | wc -l | tr -d ' ')" -eq 2
curl -fsS -b "$work/admin" "$base?id=workflow:start&do=rootplots" > "$work/gallery"
label='Gallery plot attributes retain both identities and object path'; check check_plot_attributes "$work/gallery"

curl -fsS -b "$work/admin" "$base?id=$entry&do=edit" > "$work/edit"
label='Edit reload preserves structured state'; check php -r '
    $html=file_get_contents($argv[1]);
    if (!preg_match("~id=\"root_plots_hidden\" value=\"([^\"]*)\"~",$html,$m)) exit(1);
    $actual=html_entity_decode($m[1],ENT_QUOTES|ENT_HTML5,"UTF-8");
    exit(json_decode(substr($actual,5),true) === json_decode(substr($argv[2],5),true) ? 0 : 1);
' "$work/edit" "$plots"
digest=$(sed -n 's/.*name="source_digest" value="\([^"]*\)".*/\1/p' "$work/edit" | head -1)
curl -fsSL -b "$work/admin" -F do=edit_save -F "id=$entry" -F "real_id=$entry" -F "sectok=$token" \
    -F "source_digest=$digest" -F 'log_subject=ROOT reference edited' -F 'log_content=Edited body' --form-string "root_plots=$plots" "$base" > /dev/null
curl -fsS -b "$work/admin" "$base?id=$entry" > "$work/edited"
label='Plot identities survive a subsequent edit'; check check_plot_attributes "$work/edited"

# A legacy basename shared by both files must never select either one.
legacy_name=${suffix1#*_0_}
curl -fsS -b "$work/admin" "$base?id=$entry&do=edit" > "$work/edit"
digest=$(sed -n 's/.*name="source_digest" value="\([^"]*\)".*/\1/p' "$work/edit" | head -1)
curl -fsSL -b "$work/admin" -F do=edit_save -F "id=$entry" -F "real_id=$entry" -F "sectok=$token" \
    -F "source_digest=$digest" -F 'log_subject=Legacy reference' -F 'log_content=Legacy body' \
    --form-string "root_plots=$legacy_name:hist" "$base" > /dev/null
curl -fsS -b "$work/admin" "$base?id=$entry" > "$work/legacy"
label='Ambiguous legacy reference is reported'; check has 'Several attachments have this filename' "$work/legacy"
label='Ambiguous legacy reference does not produce a plot target'; check sh -c '! grep -q "data-elog-root-url=" "$1"' _ "$work/legacy"

# Imported records may contain a comma in the original filename and a second
# attachment whose entire name happens to equal the text following that comma.
mkdir -p "$root/data/pages/oldplots" "$root/data/media/oldplots"
printf '====== Old plots ======\n' > "$root/data/pages/oldplots/start.txt"
cp "$fixture" "$root/data/media/oldplots/1_10_0_instrument_1.root"
cp "$fixture" "$root/data/media/oldplots/1_11_0_1.root"
printf 'RootPlots: instrument,1.root:canvas_test\nSubject: Old plot\n====== Old plot ======\n' > "$root/data/pages/oldplots/1.txt"
curl -fsS "$base?id=oldplots:1" > "$work/old"
label='A stored legacy comma-name reference selects its full filename, even with a matching suffix file'
check grep -Eq 'data-elog-root-url="[^"]*1_10_0_instrument_1\.root[^"]*" data-elog-root-path="canvas_test"' "$work/old"
label='Unselected ROOT file remains a normal attachment'
check grep -q '<h2>Attachment</h2>' "$work/old"
label='Legacy parsing never selects the unrelated suffix attachment'
check sh -c '! grep -Eq "data-elog-root-url=\"[^\"]*1_11_0_1.root" "$1"' _ "$work/old"
printf 'RootPlots: instrument,1.root:canvas_test, 1.root:canvas_test\nSubject: Ambiguous list\n====== Ambiguous list ======\n' > "$root/data/pages/oldplots/2.txt"
cp "$fixture" "$root/data/media/oldplots/2_12_0_instrument_1.root"
cp "$fixture" "$root/data/media/oldplots/2_13_0_1.root"
curl -fsS "$base?id=oldplots:2" > "$work/old-list"
label='Ambiguous legacy list offers original ROOT files instead of guessing'
check has 'This old plot list has ambiguous separators' "$work/old-list"
label='Ambiguous legacy list has no automatic plot target'
check sh -c '! grep -q "data-elog-root-url=" "$1"' _ "$work/old-list"
label='Both source files can be downloaded from an ambiguous old list'
check sh -c 'grep -Eq "2_12_0_instrument_1.root[^\"]*\" download" "$1" && grep -Eq "2_13_0_1.root[^\"]*\" download" "$1"' _ "$work/old-list"
curl -fsS "$base?id=oldplots:start&mode=full&find_id=2" > "$work/old-list-preview"
label='Full view links to the entry without expanding ambiguous ROOT metadata'
check sh -c 'grep -Eq "href=\"[^\"]*oldplots(%3A|:)2[^\"]*\">View ROOT attachments</a>" "$1" && ! grep -Fq "This old plot list has ambiguous separators" "$1"' _ "$work/old-list-preview"

# Even two syntactically complete fragments can also name one object with
# punctuation in its path. The old text cannot distinguish these meanings.
printf 'RootPlots: a.root:dir,b.root:h\nSubject: Old paths\n====== Old paths ======\n' > "$root/data/pages/oldplots/3.txt"
cp "$fixture" "$root/data/media/oldplots/3_a.root"
cp "$fixture" "$root/data/media/oldplots/3_b.root"
curl -fsS "$base?id=oldplots:3" > "$work/old-paths"
label='Legacy object path that resembles two files retains the exact recorded text'
check has 'a.root:dir,b.root:h' "$work/old-paths"
label='Old object path never auto-selects an unrelated second file'
check sh -c '! grep -q "data-elog-root-url=" "$1" && grep -Fq "ambiguous separators" "$1"' _ "$work/old-paths"

# Imported instruments may record a nonzero attachment index.
printf 'RootPlots: json:[{"suffix":"10_1_instrument.root","path":"canvas_test"}]\nSubject: Imported ROOT\n====== Imported ROOT ======\n' > "$root/data/pages/oldplots/4.txt"
cp "$fixture" "$root/data/media/oldplots/4_10_1_instrument.root"
curl -fsS "$base?id=oldplots:4" > "$work/imported-index"
label='Structured references bind to the exact entry and nonzero attachment index'
check grep -Eq 'data-elog-root-url="[^"]*4_10_1_instrument\.root[^"]*" data-elog-root-path="canvas_test"' "$work/imported-index"
