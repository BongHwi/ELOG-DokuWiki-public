# Quick Start Guide

Get ELOG-DokuWiki running in 5 minutes.

## Prerequisites

- [Docker](https://docs.docker.com/get-docker/) and [Docker Compose](https://docs.docker.com/compose/install/)

## Installation

### 1. Clone the repository

```bash
git clone https://github.com/BongHwi/ELOG-DokuWiki-public.git
cd ELOG-DokuWiki-public
```

### 2. Build and start

```bash
./start.sh --build    # Build image and start container
```

### 3. Run setup

```bash
./setup.sh            # Create admin account and initial logbook
```

The setup script will:
1. Start the Docker container if not already running
2. Create an admin account (username, password, email)
3. Retain the image's default ACL rules
4. Optionally create an initial logbook

### 4. Access ELOG

Open [http://127.0.0.1:8081](http://127.0.0.1:8081) in your browser and log in with the admin credentials you created.

## Manual Installation (without Docker)

1. Install DokuWiki: https://www.dokuwiki.org/install
2. Copy `lib/tpl/elog/` to your DokuWiki's `lib/tpl/` directory
3. Set `$conf['template'] = 'elog';` in `conf/local.php`
4. Install the plugins listed in `plugins.conf`, and copy `lib/plugins/elogguard/` to your DokuWiki's `lib/plugins/` directory
   - Copy `conf/mime.local.conf.dist` to `conf/mime.local.conf` so that ROOT files can be attached
5. Run `./install-frontend-assets.sh /path/to/dokuwiki` on the installation host to serve the ROOT viewer and Bootstrap stylesheet locally. For an offline host, pass the official `jsroot-7.8.0.tgz` and `bootstrap-5.3.3.tgz` archives as the second and third arguments. The installer verifies both archives before installing.
6. See `conf/*.dist` files for recommended configuration

## Common Operations

### Create a logbook

1. Log in as admin
2. Open **Home**.
3. Enter a name next to **New Logbook** and click the button.
4. Under **Configure** → **Access Control List Management**, grant the shift group access to its logbook.

### Create a log entry

1. Navigate to a logbook
2. Click **New Log**
3. Fill in the type, tags, subject, and content
4. Click **Create Log**

### Stop the application

```bash
docker compose down
```

### Rebuild after plugin or Dockerfile changes

```bash
./start.sh --build
```

## Troubleshooting

**Permission errors on data/ directory**
The Docker container runs as `www-data` (UID 33). Set ownership accordingly:
```bash
sudo chown -R 33:33 data/
```

**Port 8081 already in use**
Edit `docker-compose.yml` and change the port mapping (e.g., `127.0.0.1:8082:80`).

**Reset configuration**
The configuration volume contains your accounts, password hashes and permissions. Back it up before a deliberate reset. See the [backup instructions](docs/DEPLOYMENT.md#backups).
```bash
docker compose down -v    # removes volumes
./start.sh --build        # rebuilds with fresh config
./setup.sh                # reconfigure admin account
```
