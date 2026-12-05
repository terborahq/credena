#!/usr/bin/env bash
# Install Credena on a Debian or Ubuntu systemd host.
set -Eeuo pipefail
export LC_ALL=C

APP_DIR=/opt/credena
CADDYFILE=/etc/caddy/Caddyfile
FPM_SOCKET=/run/php/credena.sock
MONITOR_CRONTAB=/etc/cron.d/credena-monitor

fail() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }

from_temporary_checkout() (
  local work
  work=$(mktemp -d)
  trap 'rm -rf -- "$work"' EXIT
  trap 'exit 130' INT
  trap 'exit 143' TERM
  printf 'Fetching Credena from GitHub...\n'
  if command -v git >/dev/null; then
    git clone --quiet --depth 1 --branch main https://github.com/terborahq/credena.git "$work/credena"
  else
    mkdir -- "$work/credena"
    curl -fsSL https://github.com/terborahq/credena/archive/refs/heads/main.tar.gz -o "$work/credena.tar.gz"
    tar -xzf "$work/credena.tar.gz" --strip-components=1 -C "$work/credena"
  fi
  bash "$work/credena/deploy/install.sh"
)

ask() {
  local answer
  printf '%s%s: ' "$1" "${2:+ [$2]}" >&3
  IFS= read -r answer <&3 || return 1
  printf '%s' "${answer:-${2:-}}"
}

valid_hostname() {
  local host=$1 label
  local -a labels
  [[ ${#host} -le 253 && $host == *.* && $host != *..* && $host != *. &&
     $host != *[!a-z0-9.-]* && ${host##*.} == *[a-z]* ]] || return 1
  IFS=. read -r -a labels <<< "$host"
  for label in "${labels[@]}"; do
    [[ ${#label} -ge 1 && ${#label} -le 63 && $label != -* && $label != *- ]] || return 1
  done
}

native_php_version() {
  case "$1:$2" in
    debian:13) printf '8.4' ;;
    ubuntu:24.04) printf '8.4' ;;
    ubuntu:26.04) printf '8.5' ;;
    *) return 1 ;;
  esac
}

install_sury_repository() (
  local suite=$1 version=$2 work
  work=$(mktemp -d)
  trap 'rm -rf -- "$work"' EXIT

  curl --fail --silent --show-error --location --retry 3 \
    https://packages.sury.org/debsuryorg-archive-keyring.deb -o "$work/keyring.deb"
  dpkg -i "$work/keyring.deb"
  install -m 0644 /dev/stdin /etc/apt/sources.list.d/credena-php.sources <<APT
Types: deb
URIs: https://packages.sury.org/php/
Suites: $suite
Components: main
Signed-By: /usr/share/keyrings/debsuryorg-archive-keyring.gpg
APT
  # Keep the selected PHP version and its common package on the same archive.
  install -m 0644 /dev/stdin /etc/apt/preferences.d/credena-php <<APT
Package: php$version-* php-common
Pin: origin packages.sury.org
Pin-Priority: 1000
APT
)

install_caddy_repository() (
  local keyring=/usr/share/keyrings/caddy-stable-archive-keyring.gpg
  local repository=https://dl.cloudsmith.io/public/caddy/stable
  local key_dir
  key_dir=$(mktemp -d)
  trap 'rm -rf -- "$key_dir"' EXIT

  curl --fail --silent --show-error --location --retry 3 "$repository/gpg.key" -o "$key_dir/caddy.asc"
  gpg --batch --dearmor --output "$key_dir/caddy.gpg" "$key_dir/caddy.asc"
  install -m 0644 "$key_dir/caddy.gpg" "$keyring"
  printf 'deb [signed-by=%s] %s/deb/debian any-version main\n' "$keyring" "$repository" |
    install -m 0644 /dev/stdin /etc/apt/sources.list.d/caddy-stable.list
  # Prefer Caddy's stable package over the distro copy, even with a configured target release.
  install -m 0644 /dev/stdin /etc/apt/preferences.d/credena-caddy <<'APT'
Package: caddy
Pin: origin dl.cloudsmith.io
Pin-Priority: 1000
APT
)

render_caddy() {
  local hostname=$1
  shift
  local bind_line=
  if (($#)); then
    printf -v bind_line '    bind %s\n' "$*"
  fi
  cat <<CADDY

# BEGIN Credena
$hostname {
${bind_line}    root * $APP_DIR/public
    php_fastcgi unix/$FPM_SOCKET {
        env HTTPS on
    }
    encode zstd gzip
    file_server
    header {
        -Server
        Strict-Transport-Security "max-age=31536000"
    }
}
# END Credena
CADDY
}

render_pool() {
  cat <<POOL
[credena]
user = credena
group = credena
listen = $FPM_SOCKET
listen.owner = caddy
listen.group = caddy
listen.mode = 0660
pm = ondemand
pm.max_children = 4
pm.process_idle_timeout = 10s
pm.max_requests = 500
clear_env = yes
php_admin_value[upload_max_filesize] = 512M
php_admin_value[post_max_size] = 520M
php_admin_value[max_input_time] = 600
security.limit_extensions = .php
php_admin_flag[display_errors] = off
php_admin_flag[log_errors] = on
php_value[memory_limit] = 256M
POOL
}

check_caddy_service() {
  local action command_line
  for action in ExecStart ExecReload; do
    command_line=$(systemctl show caddy.service --property="$action" --value)
    [[ $command_line =~ --config[=[:space:]]+/etc/caddy/Caddyfile([[:space:];}]|$) ]] ||
      fail "caddy.service must use $CADDYFILE in $action. Check systemctl cat caddy."
  done
  [[ -f $CADDYFILE ]] || fail "Could not find $CADDYFILE."
}

check_caddy_hostname() {
  # Check adapted routes, including imported files and HTTP-only site blocks.
  # shellcheck disable=SC2016
  caddy adapt --config "$CADDYFILE" --adapter caddyfile |
    "$php_cli" -r '
      $config = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
      foreach (new RecursiveIteratorIterator(
          new RecursiveArrayIterator($config["apps"]["http"]["servers"] ?? []),
          RecursiveIteratorIterator::SELF_FIRST
      ) as $key => $value) {
          if ($key === "host" && is_array($value) && in_array($argv[1], array_map("strtolower", $value), true)) {
              fwrite(STDERR, "The hostname already appears in Caddy: ".$argv[1].PHP_EOL);
              exit(1);
          }
      }' "$1" || fail 'Could not reserve the Credena hostname. Check the current Caddyfile or choose another hostname.'
}

# Validate beside the service's Caddyfile so relative imports keep their meaning.
# Replace the resolved target atomically to preserve a Caddyfile symlink.
publish_caddy() (
  local hostname=$1 mode=$2 target candidate backup replacement published_checksum original_checksum
  shift 2
  target=$(realpath -e -- "$CADDYFILE")
  candidate=$(mktemp "$(dirname -- "$CADDYFILE")/.Caddyfile.credena.XXXXXX")
  replacement=
  trap 'rm -f -- "$candidate"; if [[ -n $replacement ]]; then rm -f -- "$replacement"; fi' EXIT
  backup=$(mktemp "$(dirname -- "$CADDYFILE")/.Caddyfile.before-credena.XXXXXX")
  cat -- "$target" > "$backup"
  cp --preserve=all -- "$target" "$candidate"
  cmp -s -- "$backup" "$candidate" || fail 'The Caddyfile changed while being copied. Try again after reviewing it.'
  if grep -Fqx '# BEGIN Credena' "$candidate"; then fail 'A Credena block is already present in the Caddyfile.'; fi
  # Add a newline even when the previous config file had none.
  render_caddy "$hostname" "$@" >> "$candidate"
  caddy validate --config "$candidate" --adapter caddyfile ||
    fail 'The combined Caddy configuration is invalid. The original file was preserved.'
  published_checksum=$(sha256sum < "$candidate")
  original_checksum=$(sha256sum < "$backup")
  replacement=$(mktemp "$(dirname -- "$target")/.Caddyfile.credena.XXXXXX")
  cp --preserve=all -- "$candidate" "$replacement"
  [[ $(realpath -e -- "$CADDYFILE") == "$target" && $(sha256sum < "$target") == "$original_checksum" ]] ||
    fail 'The Caddyfile changed during validation. The newer file was preserved.'
  mv -fT -- "$replacement" "$target"
  if ! systemctl "$mode" caddy.service; then
    if [[ $(realpath -e -- "$CADDYFILE") == "$target" && $(sha256sum < "$target") == "$published_checksum" ]]; then
      cp --preserve=all -- "$candidate" "$replacement"
      cat -- "$backup" > "$replacement"
      mv -fT -- "$replacement" "$target"
      fail "Caddy could not apply the Credena block. The original Caddyfile was restored from $backup."
    fi
    fail "Caddy reload failed and the Caddyfile changed concurrently. Review it against $backup."
  fi
  printf 'Original Caddyfile backup: %s\n' "$backup"
)

choose_database() {
  local choice
  printf '1) SQLite\n2) MariaDB / MySQL\n3) PostgreSQL\n' >&3
  choice=$(ask 'Database backend' '1') || fail 'Could not read the database choice.'
  database_packages=()
  database_service=
  case $choice in
    1)
      database=sqlite
      database_label=SQLite
      database_extension=sqlite3
      ;;
    2)
      database=mysql
      database_label='MariaDB / MySQL'
      database_extension=mysql
      database_packages=(mariadb-server mariadb-client)
      database_service=mariadb.service
      ;;
    3)
      database=pgsql
      database_label=PostgreSQL
      database_extension=pgsql
      database_packages=(postgresql postgresql-client)
      database_service=postgresql.service
      ;;
    *) fail 'Choose 1 for SQLite, 2 for MariaDB / MySQL, or 3 for PostgreSQL.' ;;
  esac
}

db_root() {
  env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin "$mysql_client" --no-defaults --protocol=socket --user=root "$@"
}

pg_root() {
  local db=$1
  shift
  runuser -u postgres -- env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin \
    psql -X --no-password --set=ON_ERROR_STOP=1 --username=postgres --dbname="$db" "$@"
}

check_database() {
  local conflicts
  case $database in
    mysql)
      if ! mysql_client=$(command -v mariadb) && ! mysql_client=$(command -v mysql); then
        fail 'Install the local MariaDB or MySQL client before using this backend.'
      fi
      if ! db_port=$(db_root -NBe 'SELECT @@port WHERE @@skip_networking = 0') || [[ ! $db_port =~ ^[0-9]+$ ]]; then
        fail 'MariaDB / MySQL must accept local root socket administration and loopback TCP connections.'
      fi
      conflicts=$(db_root -NBe "SELECT EXISTS (SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='credena')
        OR EXISTS (SELECT 1 FROM mysql.user WHERE User='credena')")
      ;;
    pgsql)
      command -v psql >/dev/null || fail 'Install the local PostgreSQL client before using this backend.'
      if ! db_port=$(pg_root postgres -Atqc "SELECT current_setting('port') WHERE current_setting('listen_addresses') <> ''") ||
        [[ ! $db_port =~ ^[0-9]+$ ]]; then
        fail 'PostgreSQL must accept local administration as the postgres OS user and loopback TCP connections.'
      fi
      conflicts=$(pg_root postgres -Atqc "SELECT
        (EXISTS (SELECT 1 FROM pg_database WHERE datname = 'credena')
        OR EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'credena'))::int")
      ;;
    sqlite) return 0 ;;
  esac
  [[ $conflicts == 0 ]] || fail "A $database_label database or account named credena already exists."
}

prepare_database() {
  local db_password
  db_name=var/credena.sqlite
  db_settings=
  [[ $database != sqlite ]] || return 0
  db_name=credena
  # shellcheck disable=SC2016
  db_password=$("$php_cli" -r 'echo bin2hex(random_bytes(32));')
  if [[ $database == mysql ]]; then
    db_root -e 'CREATE DATABASE credena CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
    database_created=1
    db_root <<SQL
CREATE USER 'credena'@'127.0.0.1' IDENTIFIED BY '$db_password';
SQL
    db_user_created=1
    db_root <<'SQL'
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES ON credena.* TO 'credena'@'127.0.0.1';
SQL
  else
    pg_root postgres <<SQL
CREATE ROLE credena LOGIN PASSWORD '$db_password';
SQL
    db_user_created=1
    pg_root postgres -c "CREATE DATABASE credena OWNER credena ENCODING 'UTF8' TEMPLATE template0"
    database_created=1
    pg_root postgres -c 'REVOKE CONNECT, TEMPORARY ON DATABASE credena FROM PUBLIC'
    # Older clusters may grant CREATE on the public schema to all roles.
    pg_root credena -c 'REVOKE CREATE ON SCHEMA public FROM PUBLIC; GRANT USAGE, CREATE ON SCHEMA public TO credena'
  fi
  printf -v db_settings 'DB_HOST=127.0.0.1\nDB_PORT=%s\nDB_USERNAME=credena\nDB_PASSWORD=%s\n' "$db_port" "$db_password"
}

cleanup_database() {
  case $database in
    mysql)
      if ((database_created)); then db_root -e 'DROP DATABASE credena' || true; fi
      if ((db_user_created)); then db_root -e "DROP USER 'credena'@'127.0.0.1'" || true; fi
      ;;
    pgsql)
      if ((database_created)); then pg_root postgres -c 'DROP DATABASE credena' || true; fi
      if ((db_user_created)); then pg_root postgres -c 'DROP ROLE credena' || true; fi
      ;;
  esac
}

cleanup_install() {
  local status=$?
  trap - EXIT
  if ((status != 0)); then
    printf 'ERROR: Installation stopped while %s (exit %s).\n' "$install_phase" "$status" >&2
    if ((app_published)); then
      printf 'Credena is available at %s and its database was retained for recovery.\n' "$APP_DIR" >&2
      show_admin_credentials >&2
    fi
  fi
  if [[ -n $stage && -d $stage ]]; then rm -rf -- "$stage"; fi
  if ((status != 0 && app_published == 0)); then
    cleanup_database
    if ((system_user_created)); then userdel credena || true; fi
  fi
  exit "$status"
}

wait_for_fpm() {
  local attempt
  for ((attempt=0; attempt<50; attempt++)); do
    [[ ! -S $FPM_SOCKET ]] || return 0
    sleep .2
  done
  return 1
}

php_has() {
  # shellcheck disable=SC2016
  "$1" -r 'foreach (array_slice($argv, 1) as $e) { if (!extension_loaded($e)) exit(1); }' "${@:2}"
}

# Env settings from the calling shell must not replace the generated .env.
as_credena() {
  runuser -u credena -- env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin HOME="$stage" "$@"
}

create_admin() {
  # Pass the generated password through stdin so it stays out of command arguments.
  # shellcheck disable=SC2016
  admin_password=$("$php_cli" -r 'echo bin2hex(random_bytes(24));')
  as_credena "$php_cli" -d memory_limit=256M "$stage/bin/create-admin-user.php" "$admin_email" admin <<< "$admin_password"
}

check_monitor_runtime() {
  # shellcheck disable=SC2016
  if ! php_has "$php_cli" curl ||
    ! "$php_cli" -r '$version = phpversion("swoole"); exit($version !== false && version_compare($version, "6.3.0", ">=") ? 0 : 1);'; then
    fail "Enable cURL and Swoole 6.3 or newer in $php_cli for the monitoring cron. See deploy/README.md."
  fi
}

publish_monitor_cron() (
  local staged
  staged=$(mktemp -- "$(dirname -- "$MONITOR_CRONTAB")/.credena-monitor.XXXXXX")
  trap 'rm -f -- "$staged"' EXIT
  cat > "$staged" <<CRON
# Credena DNS abuse monitoring (hourly)
17 * * * * credena umask 027; $php_cli $APP_DIR/bin/monitor.php >> $APP_DIR/var/monitor.log 2>&1
CRON
  chown root:root "$staged"
  chmod 0644 "$staged"
  ln -T -- "$staged" "$MONITOR_CRONTAB" || fail "Could not publish $MONITOR_CRONTAB. Check whether a cron file already exists."
)

show_admin_credentials() {
  printf 'Administrator username: admin\nSign-in email: %s\nGenerated password: %s\n' "$admin_email" "$admin_password"
}

main() (
  case "${1:-}" in
    -h|--help)
      printf 'Usage: sudo bash install.sh\nInstalls Credena on a new VPS or alongside an existing Caddy and PHP-FPM setup. Fetches the source when run outside a checkout.\n'
      exit 0 ;;
  esac
  [[ $# == 0 ]] || fail 'Unknown arguments. Use --help.'
  [[ $EUID == 0 && -d /run/systemd/system ]] || fail 'Run as root on a booted systemd VPS.'
  # shellcheck disable=SC1091
  . /etc/os-release
  [[ $ID == debian || $ID == ubuntu ]] || fail 'This installer supports Debian and Ubuntu VPSs.'
  source_dir=''
  if [[ -n ${BASH_SOURCE[0]:-} ]]; then
    source_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)
  fi
  if [[ -z $source_dir || ! -f $source_dir/composer.lock || ! -f $source_dir/bin/install-db.php || ! -f $source_dir/bin/monitor.php ]]; then
    from_temporary_checkout
    return
  fi
  exec 9>/run/lock/credena-install.lock
  flock -n 9 || fail 'Another Credena installer is running.'
  [[ ! -e $APP_DIR && ! -L $APP_DIR && ! -e $FPM_SOCKET ]] || fail "An installation already exists at $APP_DIR or $FPM_SOCKET."
  [[ ! -e $MONITOR_CRONTAB && ! -L $MONITOR_CRONTAB ]] || fail "The monitoring cron file already exists: $MONITOR_CRONTAB."
  if getent passwd credena >/dev/null || getent group credena >/dev/null; then
    fail 'The credena system user or group already exists.'
  fi

  exec 3<>/dev/tty || fail 'An interactive terminal is required.'
  printf '1) New VPS\n2) Reuse existing Caddy (including Namingo Registrar)\n' >&3
  mode=$(ask 'Installation mode' '1') || fail 'Could not read the installation mode.'
  case $mode in
    1)
      php_version=$(native_php_version "$ID" "$VERSION_ID") || fail 'New VPS mode supports Debian 13, Ubuntu 24.04 and Ubuntu 26.04.'
      if systemctl is-active --quiet caddy.service; then
        fail 'Caddy is already running. Choose alongside mode to reuse it.'
      fi
      if command -v ss >/dev/null; then
        listeners=$(ss -H -ltn '( sport = :80 or sport = :443 )')
        [[ -z $listeners ]] || fail 'TCP port 80 or 443 is already in use. Free those ports before choosing new VPS mode.'
      fi
      ;;
    2)
      systemctl is-active --quiet caddy.service || fail 'Alongside mode requires the existing Caddy service to be running.'
      command -v composer >/dev/null || fail 'Install Composer 2 before using alongside mode.'
      check_caddy_service
      active_fpm=$(systemctl list-units 'php*-fpm.service' --type=service --state=running --plain --no-legend |
        awk '$1 ~ /^php8\.([4-9]|[1-9][0-9]+)-fpm\.service$/ {sub(/^php/, "", $1); sub(/-fpm\.service$/, "", $1); print $1}' | sort -Vr)
      [[ -n $active_fpm ]] || fail 'Start a PHP-FPM 8.4 or newer service in the PHP 8 series for Credena.'
      printf 'Running PHP-FPM versions: %s\n' "${active_fpm//$'\n'/, }" >&3
      php_version=$(ask 'PHP-FPM version for Credena' "${active_fpm%%$'\n'*}") || fail 'Could not read the PHP version.'
      grep -Fxq -- "$php_version" <<< "$active_fpm" || fail 'Choose a running PHP-FPM version from the list.'
      ;;
    *) fail 'Choose 1 for a new VPS or 2 to reuse existing Caddy and PHP-FPM.' ;;
  esac

  choose_database
  php_cli=/usr/bin/php$php_version
  if [[ $mode == 2 ]]; then
    [[ -x $php_cli ]] || fail "Missing $php_cli."
    check_monitor_runtime
    systemctl cat cron.service >/dev/null 2>&1 || fail 'Install the cron package to schedule monitoring in alongside mode.'
    php_has "$php_cli" "pdo_$database" ||
      fail "Enable php$php_version-$database_extension in CLI and FPM before choosing $database_label."
    check_database
  fi
  fpm_binary=/usr/sbin/php-fpm$php_version
  fpm_service=php$php_version-fpm.service
  pool_file=/etc/php/$php_version/fpm/pool.d/credena.conf
  [[ ! -e $pool_file && ! -L $pool_file ]] || fail "The pool file already exists: $pool_file."

  panel_host=$(ask 'Credena hostname (for example, abuse.example.com)') || fail 'Could not read the hostname.'
  panel_host=${panel_host,,}
  valid_hostname "$panel_host" || fail 'Enter a DNS hostname without a scheme, port or path.'
  bind_ips=()
  if [[ $mode == 2 ]]; then
    check_caddy_hostname "$panel_host"
    bind_input=$(ask 'Caddy bind IPs (match the existing site if it uses bind, otherwise leave blank)') ||
      fail 'Could not read the bind IPs.'
    read -r -a bind_ips <<< "$bind_input"
    # shellcheck disable=SC2016
    "$php_cli" -r 'foreach (array_slice($argv, 1) as $ip) { if (!filter_var($ip, FILTER_VALIDATE_IP)) exit(1); }' "${bind_ips[@]}" ||
      fail 'Enter only space-separated IPv4 or IPv6 addresses.'
  fi

  admin_email=$(ask 'Administrator sign-in email' "admin@$panel_host") || fail 'Could not read the administrator email.'
  [[ $admin_email == ?*@?* && $admin_email != *[[:space:]]* ]] ||
    fail 'Enter a valid email address for the admin account.'

  printf '\nCredena: https://%s\nInstall path: %s\nPHP: %s (dedicated pool)\nDatabase: %s\nMonitoring: hourly at minute 17\nDNS and inbound TCP ports 80/443 must already reach this VPS.\n' \
    "$panel_host" "$APP_DIR" "$php_version" "$database_label" >&3
  answer=$(ask 'Install Credena now? (y/N)' 'N') || fail 'Could not read confirmation.'
  [[ ${answer,,} == y || ${answer,,} == yes ]] || fail 'Installation cancelled.'

  umask 027
  if [[ $mode == 1 ]]; then
    apt-get update
    DEBIAN_FRONTEND=noninteractive apt-get install -y ca-certificates curl gpg
    case "$ID:$VERSION_ID" in
      debian:13) install_sury_repository trixie "$php_version" ;;
      ubuntu:24.04) install_sury_repository noble "$php_version" ;;
      ubuntu:26.04) install_sury_repository resolute "$php_version" ;;
    esac
    install_caddy_repository
    apt-get -o APT::Update::Error-Mode=any update
    DEBIAN_FRONTEND=noninteractive apt-get install -y composer caddy cron unzip fonts-dejavu-core \
      "php$php_version-cli" "php$php_version-fpm" "php$php_version-intl" "php$php_version-mbstring" \
      "php$php_version-$database_extension" "php$php_version-xml" "php$php_version-curl" "php$php_version-swoole" \
      "${database_packages[@]}"
    phpdismod -v "$php_version" -s fpm swoole
    check_monitor_runtime
    if [[ -n $database_service ]]; then
      systemctl enable --now "$database_service"
    fi
    check_database
    check_caddy_service
    check_caddy_hostname "$panel_host"
  fi
  [[ -x $fpm_binary && -d $(dirname -- "$pool_file") ]] || fail "The standard PHP-FPM layout for PHP $php_version is required."
  [[ $php_version =~ ^8\.([4-9]|[1-9][0-9]+)$ ]] || fail 'Credena requires PHP 8.4 or later in the PHP 8 series.'
  php_has "$php_cli" intl mbstring openssl xmlwriter zlib pdo "pdo_$database" ||
    fail "Enable the Credena PHP extensions for $php_version in both CLI and FPM. See deploy/README.md."
  fpm_modules=$("$fpm_binary" -m)
  for extension in intl mbstring openssl xmlwriter zlib "pdo_$database"; do
    if ! grep -Fxiq -- "$extension" <<< "$fpm_modules"; then
      fail "Enable $extension in PHP-FPM $php_version before installing."
    fi
  done
  if ! getent passwd caddy >/dev/null || ! getent group caddy >/dev/null; then
    fail 'The caddy system user and group are required.'
  fi

  stage=
  database_created=0
  db_user_created=0
  system_user_created=0
  app_published=0
  install_phase='preparing application files'
  trap cleanup_install EXIT
  trap 'exit 130' INT
  trap 'exit 143' TERM
  useradd --system --user-group --no-create-home --home-dir "$APP_DIR" --shell /usr/sbin/nologin credena
  system_user_created=1
  stage=$(mktemp -d /opt/.credena-install.XXXXXX)
  cp -R -- "$source_dir"/{app,bin,bootstrap,composer.json,composer.lock,database,public,resources,routes} "$stage/"
  # Build from the checkout without copying any local app configuration or state.
  rm -f -- "$stage/public/assets/"{tabler.min.js,tabler.min.css}
  mkdir -m 0750 "$stage/var"
  chown -Rh credena:credena "$stage"
  install_phase='installing Composer dependencies'
  (
    cd -- "$stage"
    as_credena "$php_cli" "$(command -v composer)" install --no-dev --optimize-autoloader --no-interaction
  )
  install_phase='initializing the database'
  prepare_database
  sed -e "s|^APP_URL=.*|APP_URL=https://$panel_host|" -e "s|^APP_DOMAIN=.*|APP_DOMAIN=$panel_host|" \
    -e "s|^DB_DRIVER=.*|DB_DRIVER=$database|" -e "s|^DB_DATABASE=.*|DB_DATABASE=$db_name|" \
    "$source_dir/env-sample" > "$stage/.env"
  printf '%s' "$db_settings" >> "$stage/.env"
  unset db_settings
  chown root:credena "$stage/.env"
  chmod 0640 "$stage/.env"
  as_credena "$php_cli" "$stage/bin/install-db.php"
  if [[ $database == mysql ]]; then
    install_phase='restricting the MariaDB / MySQL account'
    db_root <<'SQL'
REVOKE CREATE, ALTER, INDEX, REFERENCES ON credena.* FROM 'credena'@'127.0.0.1';
SQL
  fi
  install_phase='creating the administrator'
  printf '\nCreating the admin account with a generated password...\n'
  create_admin
  install_phase='publishing the application'
  printf 'Publishing Credena to %s...\n' "$APP_DIR"
  rm -rf -- "$stage/.config" "$stage/.cache" "$stage/.local"
  chown -Rh root:credena "$stage"
  chmod -R g+rX,o-rwx "$stage"
  chown -Rh credena:credena "$stage/var"
  chmod 0755 "$stage"
  chmod -R a+rX "$stage/public"
  mv -T --no-clobber -- "$stage" "$APP_DIR"
  [[ ! -d $stage ]] || fail "The install path already exists: $APP_DIR."
  app_published=1

  install_phase='configuring PHP-FPM'
  printf 'Configuring the Credena PHP-FPM pool...\n'
  render_pool | install -m 0644 /dev/stdin "$pool_file"
  fpm_action=reload
  if [[ $mode == 1 ]] && ! systemctl is-active --quiet "$fpm_service"; then fpm_action=start; fi
  if ! "$fpm_binary" -t || ! systemctl "$fpm_action" "$fpm_service" || ! wait_for_fpm; then
    rm -f -- "$pool_file"
    if systemctl is-active --quiet "$fpm_service"; then systemctl reload "$fpm_service" || true; fi
    fail "PHP-FPM could not load the Credena pool. App files were retained at $APP_DIR."
  fi

  install_phase='configuring Caddy'
  printf 'Configuring Caddy for %s...\n' "$panel_host"
  caddy_action=reload
  if [[ $mode == 1 ]]; then
    systemctl enable "$fpm_service" caddy.service
    if ! systemctl is-active --quiet caddy.service; then caddy_action=start; fi
  fi
  publish_caddy "$panel_host" "$caddy_action" "${bind_ips[@]}"

  install_phase='scheduling monitoring'
  printf 'Scheduling hourly monitoring as the credena user...\n'
  systemctl enable --now cron.service
  publish_monitor_cron
  printf 'Monitoring schedule: %s (configure sources in Settings and %s/.env)\n' "$MONITOR_CRONTAB" "$APP_DIR"
  printf '\nCredena configured at https://%s/login\nApp and environment: %s\n' "$panel_host" "$APP_DIR"
  show_admin_credentials
  printf 'Configure SMTP in %s/.env to enable registration and password reset emails.\n' "$APP_DIR"
)

if [[ ${BASH_SOURCE[0]:-} == "$0" || -z ${BASH_SOURCE[0]:-} ]]; then main "$@"; fi
