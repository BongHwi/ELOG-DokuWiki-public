# Architecture

## Overview

ELOG-DokuWiki is a template-driven application built on DokuWiki. The template handles web forms and views. The `elogguard` plugin enforces append-only saves and exposes `plugin.elogguard.createEntry` to XML-RPC clients.

## Template-Driven Design

The web interface lives in `lib/tpl/elog/`.

- **`elog_functions.php`** — Core business logic. Handles action interception, form rendering, log listing, image uploads, logbook management, and ACL checks.
- **`main.php`** — Bootstrap 5 layout template. Header navigation, action bar, metadata display, and logbook listing.
- **`css/screen.css`** / **`css/print.css`** — Styling.

## Action Interception

`elog_handle_actions()` intercepts custom `do=` parameters to provide custom form handling:

| Action | Purpose |
|--------|---------|
| `newlog` | Display the new log entry form |
| `edit` | Display the edit form for an existing entry |
| `newlog_save` | Save a new log entry via `saveWikiText()` |
| `elog_preview` | Render the unsaved body using the DokuWiki XHTML renderer |
| `edit_save` | Save edits to an existing entry (administrators only) |
| `attach` | Display the form that adds attachments to an existing entry |
| `attach_save` | Store the added attachments; the entry text is not changed |
| `upload_root_temp` | Store a ROOT file temporarily while an entry is being written |

`newlog` and `reply` require a logged-in user with Create permission on the logbook namespace. Attaching images and ROOT files also requires Upload permission there. The form and server use the same checks. Save actions require a valid security token.

## Append-Only Rule

DokuWiki ACL levels are cumulative (upload > create > edit), so the ACL alone cannot express "may create and upload, but may not edit". The `elogguard` plugin (`lib/plugins/elogguard/`) adds that rule for everyone who is not an administrator:

- A page save is allowed when it creates a new page and the user is logged in with create rights. The dedicated book-information form also permits a logbook manager to save a readable logbook's start page. Other edits, deletions and reverts are refused. This covers the web editor, the template forms and XML-RPC, because all of them save through `saveWikiText()`.
- The editor actions (`edit`, `save`, `preview`, drafts, `revert`) are turned into `show`, and section edit buttons are not rendered.
- ELOG administrator edits and deletions use the same page lock and compare the submitted source digest with the current page. A stale submission leaves the current entry and its attachments intact.
- On standard media uploads, the guard checks numbered logbook attachment IDs and staged ROOT IDs under a lock. Members can add new attachments. Only administrators can replace or delete existing ones, restore old revisions, or change their JPEG metadata.
- Command line tools (`bin/*.php`) are not restricted.

## Entry Numbers and Attachments

- The web form and the shipped XML-RPC client call `elog_create_entry()`. It holds an exclusive per-logbook filesystem lock while it finds the highest number represented on disk and saves the next page. Backups should preserve the data directories together.
- Numbers of deleted entries are not reused. Attachments are found by their `<number>_` file name prefix, so a reused number would show the deleted entry's files. The highest number is therefore taken from the pages, the change logs, the old revisions and the stored attachments.
- Attachments are stored as `data/media/[logbook]/<number>_<time>_<index>_<name>`. Only images and `.root` files with a type known to DokuWiki (`conf/mime.conf`, `conf/mime.local.conf`) are accepted, and each upload is recorded in the media change log.
- Temporary ROOT filenames include a user key, a unique numeric component and the original name. On save, only the files that the form lists and that carry the current user's key are attached. Saving an entry in that logbook also removes temporary ROOT files older than seven days.
- New `RootPlots` headers store a JSON list prefixed with `json:`. Each selection records the unique suffix of the stored file and its ROOT object path. The entry number completes the media ID. The entry and gallery read this same reference, including punctuation in the object path. For old filename-based references, a unique match renders the plot and multiple matches offer the original files for download.
- A single old reference keeps its complete filename and object path, including commas. An old value containing several `.root:` markers can represent multiple selections or punctuation inside one path. The page shows the stored text and offers the original ROOT files for inspection. New multi-plot selections record each path separately and render automatically.

## Data Model

### Log Entries

Plain text files stored at `data/pages/[logbook]/[numeric-id].txt`.

Each file contains metadata headers followed by DokuWiki syntax content:

```
Type: Shift Summary
Category: Operation
Tags: startup, beam
Author: John Doe
Subject: Morning Shift Report
====== Morning Shift Report ======

Content here...
```

The reader parses consecutive header fields at the start of a file. The rest of the page is wiki content, including any field-like lines in the body.

### Images

Stored at `data/media/[logbook]/[id]_[timestamp]_[index]_[filename]`.

## Key Functions

| Function | Purpose |
|----------|---------|
| `elog_handle_actions()` | Action routing for create/edit/save |
| `elog_render_log_form()` | Unified create/edit form with the DokuWiki toolbar, preview and file uploads |
| `elog_render_list()` | Log table with filtering, pagination, view modes |
| `elog_render_attachments()` | Image display and admin deletion |
| `elog_render_gallery()` | Photo gallery view |
| `elog_handle_logbook_admin()` | Create logbooks (site admin or logbook manager). Operators archive completed books by reducing their existing ACL grants in place. |
| `elog_get_logbooks()` | List logbooks with ACL filtering |

## Authentication & ACL

Uses DokuWiki's built-in ACL system. Permission levels:

Site administrators can assign the `logbook_manager` group in Configure > User Manager. Members can create logbooks and use the logbook menu to create or edit the start page of any logbook they can read. This role grants no entry-editing or attachment-removal access. Logbook creation requires read access to the new namespace under the existing ACL. The group can update information in readable, read-only namespaces, so remove its read access where that management access is not wanted.

| Level | Meaning |
|-------|---------|
| 0 | None |
| 1 | Read |
| 2 | Edit |
| 4 | Create |
| 8 | Upload |
| 16 | Delete |
| 255 | Admin (full access) |

Configuration files:
- `conf/users.auth.php` — User credentials (bcrypt hashed)
- `conf/acl.auth.php` — Namespace permission rules
- `conf/local.php` — Main config (ACL enabled, superuser group, registration settings)

## Docker Architecture

The `Dockerfile` builds a PHP 8.2-Apache image with:
- GD extension for image processing
- mod_rewrite for pretty URLs
- 50MB upload limit
- DokuWiki 2024-02-06b "Kaos"
- Plugins installed from pinned versions in `plugins.conf`
- The `elogguard` plugin and `conf/mime.local.conf` copied from this repository
- JSROOT 7.8.0 and Bootstrap 5.3.3 under `lib/elog-assets/`, outside the template bind mount. The browser loads the packaged files from the wiki. On manual installations without these assets the template uses the previous CDN URLs. To suppress external font requests as well, leave all six Google font family settings empty in the template configuration.

`docker-compose.yml` mounts three volumes for live editing:
- `./data` → `/var/www/html/data`
- Named volume `elog-conf` → `/var/www/html/conf` (accounts, ACLs and active configuration)
- `./lib/tpl/elog` → `/var/www/html/lib/tpl/elog`

## Log Entry Types

Hardcoded in `elog_render_log_form()`:
General, Shift Summary, Maintenance, Error/Fault, Standard Run, Calibration, Test.
