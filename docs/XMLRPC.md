# XML-RPC Automation

ELOG-DokuWiki supports automated posting via DokuWiki's XML-RPC interface using the scripts in `bin/`.

## Prerequisites

1. Enable XML-RPC in `conf/local.php`:
   ```php
   $conf['remote'] = 1;
   $conf['remoteuser'] = 'automation_user';
   ```

2. Create an automation user with the `automation` group and grant that group
   `AUTH_CREATE` (4) for text entries and `AUTH_UPLOAD` (8) in the media
   namespace for attachments. Check effective rules, including inherited,
   subnamespace, page, user and group exceptions. The default Docker ACL does
   not grant access to the automation group.

3. Required tools: `curl`, `php` (CLI) with the SimpleXML extension.

## Numbering and partial failures

The script requires the current `elogguard` plugin and ELOG template on the
server. It calls `plugin.elogguard.createEntry`, which allocates the entry number
and saves the page under the same logbook lock as the web form. Older servers do
not support this method. Switch in stages: pause writers, back up and test a
restored clone, update and verify the server first, then update and test each
client before resuming writes. Do not run old writers concurrently with the new
allocation method unless their behavior has been verified against the server.

The page is created before attachments are uploaded. If an upload fails, the script
reports the created page ID and exits with an error. Check the page and its
attachments before retrying, because retrying the whole command creates another
entry. Image and ROOT file paths are checked before the page is created. ROOT
plot metadata may therefore refer to a file whose upload did not finish.

A lost response can leave the outcome unknown, even if the client reports a
failure. Do not blindly replay the post. Inspect the target logbook and any
known page ID and attachments, then reconcile the instrument record before
choosing the next action. Exactly-once retry needs a stable instrument event ID
and a verified server/client contract that records and checks it; this project
does not provide that deduplication contract.

## Usage

### Post a new entry

```bash
export ELOG_URL="http://127.0.0.1:8081"
export ELOG_USER="automation_user"
export ELOG_PASS="your_password"

bin/elog_post.sh \
  --ns mylogbook \
  --type "General" \
  --tags "automated, test" \
  --subject "Automated Entry" \
  --body "This entry was created via XML-RPC."
```

### Post with images

```bash
bin/elog_post.sh \
  --ns mylogbook \
  --type "Shift Summary" \
  --tags "shift, morning" \
  --subject "Morning Shift" \
  --body-file /path/to/report.txt \
  --image /path/to/screenshot1.png \
  --image /path/to/plot.png
```

### Post selected ROOT objects

```bash
bin/elog_post.sh --ns mylogbook --type General --tags analysis \
  --subject "Run plots" --body "Selected canvases" \
  --root-plot /data/run.root canvas_test \
  --root-plot /data/run.root 'directory/other_canvas;1'
```

Repeat `--root-plot FILE OBJECT` for each object. The script uploads each
selected file once, even when several objects select it or the file also appears
in `--image`. File paths are resolved to canonical local paths; distinct files
with the same basename get distinct attachment identities. Object paths are
stored exactly, including punctuation. The client does not inspect the ROOT
file or verify that an object exists. ROOT files must be readable, have a
`.root` extension, and be permitted by the server's media upload configuration.
The server must support structured `RootPlots` metadata.

### Using a config file

Create a config file (e.g., `~/.elog.conf`):
```bash
ELOG_URL="http://127.0.0.1:8081"
ELOG_USER="automation_user"
ELOG_PASS="your_password"
```

Secure it and use:
```bash
chmod 600 ~/.elog.conf
bin/elog_post.sh --config ~/.elog.conf --ns mylogbook ...
```

### Using netrc (recommended)

To avoid exposing credentials in environment variables or process listings:

Create `~/.netrc`:
```
machine 127.0.0.1
  login automation_user
  password your_password
```

```bash
chmod 600 ~/.netrc
export ELOG_URL="http://127.0.0.1:8081"
export ELOG_NETRC="$HOME/.netrc"

bin/elog_post.sh --ns mylogbook ...
```

## Authentication Modes

### Basic Auth (default)

Uses HTTP Basic authentication. Works when Apache/PHP passes the `Authorization` header through to `xmlrpc.php`.

### Cookie Auth

For setups where the `Authorization` header is stripped (e.g., some nginx/php-fpm configurations):

```bash
export ELOG_AUTH="cookie"
export ELOG_URL="http://127.0.0.1:8081"
export ELOG_USER="automation_user"
export ELOG_PASS="your_password"

bin/elog_post.sh --ns mylogbook ...
```

Each invocation authenticates via `dokuwiki.login` and uses the resulting
session cookie for its requests. An existing `ELOG_COOKIEJAR` is refreshed at
the start, so an expired session does not prevent a new post. Cookie mode also
accepts credentials from `ELOG_NETRC` for the host in `ELOG_URL`.

## Full Options

```
Usage:
  elog_post.sh [--config FILE] --ns NS --type TYPE --tags TAGS \
    --subject SUBJECT (--body TEXT | --body-file FILE) \
    [--category CAT] [--author NAME] [--image PATH ...] \
    [--root-plot FILE OBJECT ...]

Environment:
  ELOG_URL       Base URL of DokuWiki (e.g. http://127.0.0.1:8081)
  ELOG_AUTH       Auth mode: basic (default) or cookie
  ELOG_NETRC      Path to a curl netrc file (recommended)
  ELOG_USER       Username (if not using ELOG_NETRC)
  ELOG_PASS       Password (if not using ELOG_NETRC)
  ELOG_COOKIEJAR  Path to a curl cookie jar (for cookie mode)
  ELOG_AUTHOR     Default author line embedded in page text
```

## How It Works

1. Constructs the page content with metadata headers, including any ROOT selections.
2. Calls `plugin.elogguard.createEntry`, which allocates a number and creates the page on the server.
3. Uploads attachments via `wiki.putAttachment`. ROOT selections use a stable
   attachment suffix in the metadata so each object resolves to its exact file.
