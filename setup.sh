#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")"

echo "============================================"
echo "  ELOG-DokuWiki Setup"
echo "============================================"
echo ""

# Detect if running inside Docker or on host
CONTAINER_NAME="elog-dokuwiki"
IN_DOCKER=false
if [ -f /.dockerenv ]; then
  IN_DOCKER=true
fi

# --- Helper: run a PHP command (inside container or locally) ---
run_php() {
  if [ "$IN_DOCKER" = true ]; then
    if [ "$(id -u)" = 0 ]; then
      runuser -u www-data -- php -r "$@"
    else
      php -r "$@"
    fi
  else
    docker compose exec -T --user www-data dokuwiki php -r "$@"
  fi
}

# --- Step 1: Build and start containers ---
echo "Step 1: Docker containers"

if [ "$IN_DOCKER" = true ]; then
  echo "  [skip] Running inside container"
elif docker compose ps --status running 2>/dev/null | grep -q "$CONTAINER_NAME"; then
  echo "  [skip] Container already running"
else
  read -rp "  Build and start Docker containers? [Y/n]: " do_docker
  if [[ ! "$do_docker" =~ ^[Nn] ]]; then
    echo "  Building and starting..."
    docker compose up -d --build
    echo "  Waiting for container to be ready..."
    sleep 3
  else
    echo "  Skipped. Run 'docker compose up -d --build' manually."
    echo ""
    echo "  For manual (non-Docker) installation:"
    echo "  1. Install DokuWiki: https://www.dokuwiki.org/install"
    echo "  2. Copy lib/tpl/elog/ to your DokuWiki's lib/tpl/ directory"
    echo "  3. Set \$conf['template'] = 'elog'; in conf/local.php"
    echo "  4. Install plugins listed in plugins.conf"
    echo ""
    exit 0
  fi
fi
echo ""

# --- Step 2: Create admin account ---
echo "Step 2: Admin account setup"

# Check for an existing admin account, including on installations where other
# users have already registered.
has_users=false
if [ "$IN_DOCKER" = true ]; then
  existing=$(cat /var/www/html/conf/users.auth.php)
else
  existing=$(docker compose exec -T dokuwiki cat /var/www/html/conf/users.auth.php)
fi
if printf '%s\n' "$existing" | awk -F: '$0 !~ /^#/ && NF >= 5 && ("," $5 ",") ~ /,admin,/ { found = 1 } END { exit !found }'; then
  has_users=true
fi

if [ "$has_users" = true ]; then
  echo "  [skip] An admin account already exists"
else
  while true; do
    read -rp "  Admin username [admin]: " admin_user
    admin_user="${admin_user:-admin}"
    admin_user=$(printf '%s' "$admin_user" | tr '[:upper:]' '[:lower:]')
    if [[ "$admin_user" =~ ^[a-zA-Z0-9_-]+$ ]]; then
      if printf '%s\n' "$existing" | awk -F: -v name="$admin_user" '$0 !~ /^#/ && $1 == name { found = 1 } END { exit !found }'; then
        echo "  Username already exists. Choose another username."
      else
        break
      fi
    else
      echo "  Invalid username. Use only letters, digits, hyphens, and underscores."
    fi
  done

  while true; do
    read -rp "  Admin display name [Admin User]: " admin_name
    admin_name="${admin_name:-Admin User}"
    if [[ "$admin_name" != *":"* && "$admin_name" != *$'\n'* ]]; then
      break
    fi
    echo "  Invalid name. Colons and newlines are not allowed."
  done

  while true; do
    read -rp "  Admin email [admin@example.com]: " admin_email
    admin_email="${admin_email:-admin@example.com}"
    if [[ "$admin_email" != *":"* && "$admin_email" != *$'\n'* ]]; then
      break
    fi
    echo "  Invalid email. Colons and newlines are not allowed."
  done

  while true; do
    IFS= read -rsp "  Admin password: " admin_pass
    echo ""
    IFS= read -rsp "  Confirm password: " admin_pass2
    echo ""
    if [ -z "$admin_pass" ]; then
      echo "  Password cannot be empty."
    elif [ "$admin_pass" = "$admin_pass2" ]; then
      break
    else
      echo "  Passwords do not match. Try again."
    fi
  done

  # Generate bcrypt hash via container PHP
  echo "  Generating password hash..."
  hash=$(printf '%s' "$admin_pass" | run_php 'echo password_hash(stream_get_contents(STDIN), PASSWORD_BCRYPT);')

  if [ -z "$hash" ]; then
    echo "  ERROR: Could not generate password hash."
    exit 1
  else
    user_line="${admin_user}:${hash}:${admin_name}:${admin_email}:admin,user"
    if [ "$IN_DOCKER" = true ]; then
      printf '\n%s\n' "$user_line" >> /var/www/html/conf/users.auth.php
      chown www-data:www-data /var/www/html/conf/users.auth.php
    else
      printf '\n%s\n' "$user_line" | docker compose exec -T dokuwiki sh -c 'cat >> /var/www/html/conf/users.auth.php && chown www-data:www-data /var/www/html/conf/users.auth.php'
    fi
    echo "  [created] Admin account '${admin_user}'"
  fi

fi
echo ""

# --- Step 3: Create initial logbook (optional) ---
echo "Step 3: Initial logbook setup (optional)"
read -rp "  Create an initial logbook? (name, or Enter to skip): " logbook_name

if [ -n "$logbook_name" ]; then
  if [[ ! "$logbook_name" =~ ^[a-zA-Z0-9_-]+$ ]]; then
    echo "  Invalid logbook name. Use only letters, digits, hyphens, and underscores."
    logbook_name=""
  fi
fi

if [ -n "$logbook_name" ]; then
  logbook_name=$(printf '%s' "$logbook_name" | tr '[:upper:]' '[:lower:]')
  run_php '
    define("DOKU_INC", "/var/www/html/");
    require_once DOKU_INC . "inc/init.php";
    $name = cleanID($argv[1]);
    if ($name === "" || in_array($name, ["wiki", "playground", "help", "archive", "data", "conf", "bin", "inc"], true)) {
        fwrite(STDERR, "Invalid or reserved logbook name.\n");
        exit(1);
    }
    $id = $name . ":" . $conf["start"];
    if (is_dir(dirname(wikiFN($id)))) {
        echo "  [skip] Logbook $name already exists\n";
        exit;
    }
    saveWikiText($id, "====== $name ======\n\nLogbook created on " . date("Y-m-d") . ".", "Created new logbook");
    if (!page_exists($id)) exit(1);
    echo "  [created] Logbook $name\n";
  ' -- "$logbook_name"
fi
echo ""

echo "============================================"
echo "  Setup complete!"
echo "  Access ELOG at: http://127.0.0.1:8081"
echo "============================================"
