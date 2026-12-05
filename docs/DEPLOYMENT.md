# Deployment Guide

## Docker Deployment (Recommended)

### Prerequisites

- Docker Engine 20.10+
- Docker Compose v2

### Steps

1. Build and start:
   ```bash
   ./start.sh --build
   ```

2. Run the setup script:
   ```bash
   ./setup.sh
   ```

3. Access at `http://127.0.0.1:8081`

### Custom Port

Edit `docker-compose.yml`:
```yaml
ports:
  - "127.0.0.1:YOUR_PORT:80"
```

### Reverse Proxy (nginx)

```nginx
server {
    listen 443 ssl;
    server_name elog.example.com;

    ssl_certificate     /path/to/cert.pem;
    ssl_certificate_key /path/to/key.pem;

    location / {
        proxy_pass http://127.0.0.1:8081;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        client_max_body_size 55M;
    }
}
```

### Backups

Back up both persistent stores regularly:
- `data/` — All wiki content and media
- Docker volume `elog-conf` — Active configuration and password hashes. The repository's `conf/` contains reference files, not the active Docker configuration.

For a consistent backup, stop writes while creating both archives. The following commands stop the service and use a temporary container to read its configuration volume:

```bash
docker compose stop dokuwiki
tar czf elog-data-$(date +%Y%m%d).tar.gz data/
docker compose run -T --rm --no-deps --entrypoint tar dokuwiki -C /var/www/html -czf - conf > elog-conf-$(date +%Y%m%d).tar.gz
docker compose start dokuwiki
```

After each backup, restore both archives together into an isolated test installation with no production writers or external access. Start the restored service, log in as an administrator and a representative reader, and verify the expected access restrictions. Open representative pages and compare the bytes of an original attachment and ROOT file with the backup source. Record the backup date, restore result, and any missing files. Protect the archives as sensitive data: configuration includes password hashes and ACLs.

### Archive a logbook in place

Archiving keeps the existing namespace, page IDs, media IDs and files. It does not set a retention period or delete content. Decide the retention policy separately.

1. Record the current ACL rules and the intended readers, writers, automation accounts and administrator maintenance access. Include inherited rules and more-specific page, subnamespace, user and group rules. Save this record securely so the change can be reversed.
2. In **Admin → Access Control List Management**, select the logbook namespace (for example `mylogbook:*`). Reduce each existing writer's effective permission to read while retaining the existing reader restrictions. Do not grant `@ALL` or another group read access merely to make the archive readable. Adjust more-specific exceptions as needed; they can override a namespace rule. Include automation accounts and any groups they belong to. Administrators retain maintenance authority; account for that exception in the operating policy.
3. Verify effective access using representative accounts: authorized readers can read pages and their media; unauthorized readers cannot; former member and automation writers cannot create entries or upload. Check specific pages and subnamespaces with exceptional rules, and verify an active logbook still allows its intended writers. Pause automated writers during this check.
4. To reopen the logbook, restore the recorded rules in ACL Manager, review any changes made since the record, and repeat the access checks. Keep backups; an ACL is not a backup.

### Confidentiality and ACL preflight

A page-specific read restriction hides the entry from ELOG listings. Anyone with read access to its media namespace can still download a linked attachment by its own URL. Keep content with different reader groups in separate logbook namespaces. Check a representative page and its media with both a reader and a guest after changing ACLs. Inspect inherited grants and exceptions for individual users, groups, pages and subnamespaces.

`AUTH_CREATE` (4) allows a logged-in user to post entry text; file upload also requires `AUTH_UPLOAD` (8) in the media namespace. Confirm effective permissions for each human and automation account before a change. Keep private reader restrictions unchanged. See [XML-RPC automation](XMLRPC.md) before changing a writer's server or client.

### Upgrades

First restore a recent backup to an isolated clone and test the proposed image, active configuration, ACLs, representative content and workflows there. Check pages, attachments, ROOT plots, PDF export, logins and automation appropriate to the site. The core and plugins are pinned by this repository; a newer core is not supported merely because it builds. Review compatibility before changing versions.

After the clone passes and a current consistent backup is available, schedule the site-specific upgrade. Rebuild with `./start.sh --build` using the reviewed revision. The `data/` directory and `elog-conf` volume persist across rebuilds; existing configuration volumes do not automatically receive new defaults. Merge required configuration deliberately and recheck access and workflows.

### Enable ELOG Translation

Administrators can configure OpenAI-compatible LLM endpoints (local or external) and optional Google Cloud Translation fallback profiles directly in **Admin → ELOG Translation → Overview & Services** without editing server files. An optional `conf/elogtranslate.php` file (see [conf/elogtranslate.php.dist](../conf/elogtranslate.php.dist)) can still be used to seed static profiles from environment variables or to enforce a server-side `_allowed_endpoints` URL allowlist.

Keep the following defaults and privacy controls in mind before enabling external services:
- **Endpoint registration**: By default, administrators may enter any valid `http(s)` OpenAI-compatible base URL in the web UI. To restrict UI-registered URLs, set `_allowed_endpoints` in `conf/elogtranslate.php`.
- **Logbook scope**: Leaving a profile's allowed logbooks unchecked applies that profile to **all logbooks, including private ones**. For a local-only or confidential logbook, explicitly select only public/allowed logbooks on both external Primary and Fallback profiles so confidential entries are never sent externally.
- **On-demand & automatic translation**: By default, signed-in users with `AUTH_READ` can trigger translations on readable entries, and opening an untranslated entry in another language starts progressive chunked translation automatically using the explicit **Primary** profile (falling back to **Fallback** if Primary fails). Profiles marked **Manual only** are never used automatically. Administrators can pause user translation, turn off auto-translation, or adjust per-user/global rate limits in **Overview & Services → Access control & rate limits**.

Stored translations, usage records, and UI-registered API keys live in `data/meta/elogtranslate.sqlite3` (restricted to mode `0600` when keys are stored). Protect the data directory and backups as credentials. Use **Activity & Usage** to inspect failures, per-user volume, estimated monthly USD cost, and CSV exports.

### Plugin inventory and content review

The image installs the ten pinned plugins in `plugins.conf`. The shipped demo uses DokuWiki formatting and ELOG metadata, including a ROOT plot reference. The ELOG template supplies its own list, entry, attachment and ROOT views; it exposes PDF export through `dw2pdf`. The distribution enables `captcha` for registration and disables `commonmark` in its reference configuration. These observations describe the shipped demo and defaults, not every installed wiki or configuration.

| Pinned plugin | Review before changing it |
| --- | --- |
| `blog`, `bloglinks` | Blog syntax and navigation in local pages. |
| `discussion` | Discussion syntax and stored comments. |
| `commonmark` | Markdown content and whether the local configuration enables it. |
| `tag` | Plugin tag syntax and tag-dependent pages. ELOG's metadata tags are separate. |
| `addnewpage` | Forms or pages that use its creation syntax. |
| `move` | Local renaming and maintenance workflows. |
| `searchindex` | Search index maintenance workflows. |
| `captcha` | Registration and locally configured protection. |
| `dw2pdf` | Entry and logbook PDF export. |

Do not remove a plugin solely because the demo does not use its syntax. On an authorized local copy, inventory installed plugins, configuration and content for site-specific syntax and dependencies; review uncertain usage manually. Keep this scan and its results local rather than sending live content to an external service. Test representative rendered pages and maintenance workflows in the clone before changing plugin versions or availability.

Original wiki pages, data and ROOT files are authoritative records. PDF exports are convenient snapshots and may not preserve interactive plots or all source data; keep and back up the originals.

## Production Checklist

- [ ] Create the administrator account with `./setup.sh`
- [ ] Set up HTTPS (reverse proxy or load balancer)
- [ ] Configure email settings in the active `conf/local.php` for password reset
- [ ] Set up automated backups for `data/` and the `elog-conf` volume
- [ ] Review ACL rules in the active `conf/acl.auth.php`
- [ ] Consider disabling open registration (`$conf['openregister'] = 0`)
- [ ] Set appropriate file permissions for the active `conf/users.auth.php`

## XML-RPC Setup

To enable automated posting via XML-RPC:

1. Edit the active `conf/local.php` in the configuration volume. For example, copy it out with `docker compose cp dokuwiki:/var/www/html/conf/local.php ./local.php`, edit it, and copy it back with `docker compose cp ./local.php dokuwiki:/var/www/html/conf/local.php`:
   ```php
   $conf['remote'] = 1;
   $conf['remoteuser'] = 'automation_user';
   ```

2. Create the automation account in User Manager. Grant its group upload rights in each target logbook, for example `mylogbook:* @automation 8`. The account also needs to appear in `remoteuser`, directly or through its group.

3. See [XMLRPC.md](XMLRPC.md) for usage details.

## Upgrading an Existing Installation to the Append-Only Version

- Test a restored clone and the writer transition as described above and in [XMLRPC.md](XMLRPC.md), then rebuild the reviewed image (`./start.sh --build`). The `elogguard` plugin is part of the image.
- `conf/` is a named volume, so files added to the image later do not appear in an existing volume. Copy the upload types once:
  Merge the entries from `conf/mime.local.conf.dist` into the active `conf/mime.local.conf`. If that file does not exist, create it with `docker compose cp conf/mime.local.conf.dist dokuwiki:/var/www/html/conf/mime.local.conf`.
  Without this file, ROOT files and HEIC/AVIF images are refused as unknown file types.
- After the upgrade, users who are not administrators can no longer edit or delete entries. They correct an entry with **Reply** and add files with **Add Attachment**.
- Attachments are limited to images and `.root` files.
