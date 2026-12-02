#!/usr/bin/env bash
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=bin/elog_xmlrpc_helpers.sh
source "${HERE}/elog_xmlrpc_helpers.sh"

load_config() {
  local f="$1"
  [[ -f "$f" ]] || elog_die "config file not found: $f"

  # Warn (best-effort) if config looks too-permissive.
  local perm=""
  perm="$(stat -f '%Lp' "$f" 2>/dev/null || true)"
  if [[ -z "$perm" ]]; then
    perm="$(stat -c '%a' "$f" 2>/dev/null || true)"
  fi
  if [[ -n "$perm" ]]; then
    # last 2 digits are group/other
    local go="${perm#?}"
    if [[ "$go" != "00" ]]; then
      echo "warning: config file permissions are ${perm}; recommend chmod 600 ${f}" >&2
    fi
  fi

  # shellcheck disable=SC1090
  set -a
  source "$f"
  set +a
}

usage() {
  cat <<'EOF' >&2
Usage:
  elog_post.sh [--config FILE] --ns NS --type TYPE --tags TAGS --subject SUBJECT (--body TEXT | --body-file FILE) [--category CAT] [--author NAME] [--image PATH ...] [--root-plot FILE OBJECT ...]

Environment:
  ELOG_URL   Base URL of DokuWiki (e.g. http://127.0.0.1:8081)
  ELOG_AUTH  Auth mode: basic (default) or cookie
  ELOG_NETRC Path to a curl netrc file (recommended; avoids leaking secrets via ps)
  ELOG_USER  Username (if not using ELOG_NETRC)
  ELOG_PASS  Password (if not using ELOG_NETRC)
  ELOG_COOKIEJAR Path to a curl cookie jar (used when ELOG_AUTH=cookie)
  ELOG_AUTHOR Default author line to embed in page text (fallback when wiki metadata lacks creator)
EOF
}

config_file=""
ns=""
type=""
category=""
author=""
tags=""
subject=""
body=""
body_file=""
images=()
root_files=()
root_paths=()

# Preload config before parsing arguments (so env vars take effect).
args=("$@")
for ((i=0; i<${#args[@]}; i++)); do
  if [[ "${args[i]}" == "--config" ]]; then
    config_file="${args[i+1]:-}"
    break
  fi
done
if [[ -n "$config_file" ]]; then
  load_config "$config_file"
fi

while [[ $# -gt 0 ]]; do
  case "$1" in
    --config|--ns|--type|--category|--author|--tags|--subject|--body|--body-file|--image)
      if [[ $# -lt 2 || -z "$2" ]]; then
        echo "error: $1 requires a value" >&2
        exit 2
      fi
      ;;
  esac
  case "$1" in
    --root-plot)
      if [[ $# -lt 3 || -z "$2" || -z "$3" ]]; then
        echo "error: --root-plot requires a file and an object path" >&2
        exit 2
      fi
      root_files+=("$2"); root_paths+=("$3"); shift 3;;
    --config) shift 2;; # handled above
    --ns) ns="${2:-}"; shift 2;;
    --type) type="${2:-}"; shift 2;;
    --category) category="${2:-}"; shift 2;;
    --author) author="${2:-}"; shift 2;;
    --tags) tags="${2:-}"; shift 2;;
    --subject) subject="${2:-}"; shift 2;;
    --body) body="${2:-}"; shift 2;;
    --body-file) body_file="${2:-}"; shift 2;;
    --image) images+=("${2:-}"); shift 2;;
    -h|--help) usage; exit 0;;
    *) echo "error: unknown arg: $1" >&2; usage; exit 2;;
  esac
done

[[ -n "$ns" ]] || { echo "error: --ns required" >&2; exit 2; }
[[ -n "$type" ]] || { echo "error: --type required" >&2; exit 2; }
[[ -n "$tags" ]] || { echo "error: --tags required" >&2; exit 2; }
[[ -n "$subject" ]] || { echo "error: --subject required" >&2; exit 2; }

if [[ -n "$body" && -n "$body_file" ]]; then
  echo "error: use only one of --body or --body-file" >&2
  exit 2
fi
if [[ -z "$body" && -z "$body_file" ]]; then
  echo "error: one of --body or --body-file is required" >&2
  exit 2
fi

if [[ -n "$body_file" && ! -f "$body_file" ]]; then
  elog_die "body file not found: $body_file"
fi
for img in "${images[@]+"${images[@]}"}"; do
  [[ -f "$img" && -r "$img" ]] || elog_die "image not found or unreadable: $img"
done

# Resolve local paths before creating the page. Different spellings of the same
# file share an attachment; distinct paths, even with the same basename, do not.
root_unique=()
root_suffixes=()
root_plot_args=()
if [[ ${#root_files[@]} -gt 0 ]]; then
  elog_require_cmd php
fi
epoch="$(date +%s)"
for ((j=0; j<${#root_files[@]}; j++)); do
  file="${root_files[j]}"
  [[ -f "$file" && -r "$file" ]] || elog_die "ROOT file not found or unreadable: $file"
  [[ "$file" == *.[rR][oO][oO][tT] ]] || elog_die "ROOT file must have a .root extension: $file"
  canonical="$(php -r 'echo realpath($argv[1]);' -- "$file")"
  index=-1
  for ((k=0; k<${#root_unique[@]}; k++)); do
    if [[ "${root_unique[k]}" == "$canonical" ]]; then index=$k; break; fi
  done
  if [[ $index -eq -1 ]]; then
    index=${#root_unique[@]}
    root_unique+=("$canonical")
    # Restrict the name to a stable subset of DokuWiki's cleaned media IDs.
    stem="$(php -r '
      $name = substr(basename($argv[1]), 0, -5);
      $name = strtolower($name);
      $name = trim(preg_replace("/[^a-z0-9]+/", "_", $name), "_");
      echo $name === "" ? "file" : $name;
    ' -- "$file")"
    root_suffixes+=("${epoch}_0_$((index + 1))_${stem}.root")
  fi
  root_plot_args+=("${root_suffixes[index]}" "${root_paths[j]}")
done
root_plots=""
if [[ ${#root_files[@]} -gt 0 ]]; then
  root_plots="$(php -r '
    $plots = [];
    for ($i = 1; $i < count($argv); $i += 2) {
      $plots[] = ["suffix" => $argv[$i], "path" => $argv[$i + 1]];
    }
    $json = json_encode($plots, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
      fwrite(STDERR, "error: ROOT paths must be valid UTF-8\n");
      exit(1);
    }
    echo "json:" . $json;
  ' -- "${root_plot_args[@]}")" || exit 1
fi

elog_require_env

tmpdir="$(mktemp -d)"
cleanup() { rm -rf "$tmpdir"; [[ "${__elog_auto_cookiejar:-}" == "1" ]] && rm -f "${ELOG_COOKIEJAR:-}" || true; }
trap cleanup EXIT

if [[ "${ELOG_AUTH:-basic}" == "cookie" ]]; then
  elog_login_cookie
fi

content_file="${tmpdir}/content.txt"
if [[ -n "$body_file" ]]; then
  cp "$body_file" "${tmpdir}/body.txt"
else
  printf '%s\n' "$body" > "${tmpdir}/body.txt"
fi

# Embed an Author: line into the page text. This is used as a fallback by the
# ELOG template when DokuWiki metadata does not populate creator/last_change user
# (common with remote/XML-RPC or "external edit" changes).
author_line="$author"
if [[ -z "$author_line" ]]; then
  author_line="${ELOG_AUTHOR:-}"
fi
if [[ -z "$author_line" ]]; then
  author_line="${USER:-${LOGNAME:-${ELOG_USER:-}}}"
fi

{
  printf 'Type: %s\n' "$type"
  if [[ -n "$category" ]]; then
    printf 'Category: %s\n' "$category"
  fi
  printf 'Tags: %s\n' "$tags"
  if [[ -n "$author_line" ]]; then
    printf 'Author: %s\n' "$author_line"
  fi
  if [[ -n "$root_plots" ]]; then printf 'RootPlots: %s\n' "$root_plots"; fi
  printf 'Subject: %s\n' "$subject"
  printf '\n====== %s ======\n\n' "$subject"
  cat "${tmpdir}/body.txt"
  printf '\n'
} >"$content_file"

# Allocate the number and save under the same server-side logbook lock used by
# the web form. The server returns the assigned ID.
pageid="$(elog_xmlrpc_create_entry "$ns" "$content_file" "xmlrpc client post")"
next="${pageid##*:}"
ns="${pageid%:*}"

i=0
for img in "${images[@]+"${images[@]}"}"; do
  if [[ ${#root_unique[@]} -gt 0 ]]; then
    canonical="$(php -r 'echo realpath($argv[1]);' -- "$img")"
    is_root=0
    for root_file in "${root_unique[@]}"; do
      if [[ "$root_file" == "$canonical" ]]; then is_root=1; break; fi
    done
    [[ $is_root -eq 1 ]] && continue
  fi
  i=$((i + 1))
  base="$(basename "$img")"
  base="${base//:/_}"
  fname="${next}_${epoch}_${i}_${base}"
  mediaid="${ns}:${fname}"
  if ! elog_xmlrpc_put_attachment "$mediaid" "$img" 0; then
    elog_die "page ${pageid} was created, but attachment upload failed: ${img}"
  fi
done

for ((j=0; j<${#root_unique[@]}; j++)); do
  mediaid="${ns}:${next}_${root_suffixes[j]}"
  if ! elog_xmlrpc_put_attachment "$mediaid" "${root_unique[j]}" 0; then
    elog_die "page ${pageid} was created, but ROOT attachment upload failed: ${root_unique[j]}"
  fi
done

echo "Created: ${pageid}"
echo "URL: ${ELOG_URL%/}/doku.php?id=${pageid}"
