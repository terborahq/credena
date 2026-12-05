#!/usr/bin/env bash
# Upgrade a deployment created by deploy/install.sh.
set -Eeuo pipefail
export LC_ALL=C

APP_DIR=/opt/credena
FPM_SOCKET=/run/php/credena.sock
PHP_CONFIG=/etc/php
PHP_BIN=/usr/bin
PHP_FPM_BIN=/usr/sbin
INSTALL_LOCK=/run/lock/credena-install.lock
SYSTEM_PATH=/usr/sbin:/usr/bin:/sbin:/bin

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
  bash "$work/credena/deploy/upgrade.sh"
)

as_credena() {
  runuser -u credena -- env -i PATH="$SYSTEM_PATH" HOME="$stage" "$@" 7<&- 8<&- 9>&-
}

cleanup_upgrade() {
  local status=$? entry restored=1
  trap - EXIT
  if ((status != 0)); then
    printf 'ERROR: Upgrade stopped while %s.\n' "$phase" >&2
    if [[ -n $backup && -f $backup/index.php ]]; then
      # Restore the previous app. Successful additive migrations stay applied.
      if [[ -f $backup/credena-fpm.conf ]] && ! cp -p -- "$backup/credena-fpm.conf" "$pool"; then
        restored=0
      fi
      for entry in "${payload[@]}"; do
        if [[ -e $backup/$entry ]]; then
          if ! rm -rf -- "${APP_DIR:?}/${entry:?}" || ! mv -T -- "$backup/$entry" "$APP_DIR/$entry"; then
            restored=0
          fi
        fi
      done
      if ((restored)) && mv -fT -- "$backup/index.php" "$APP_DIR/public/index.php"; then
        systemctl reload "$fpm_service" || true
      else
        printf 'ERROR: Could not restore all previous application files.\n' >&2
      fi
      printf 'Check %s and the PHP-FPM journal before retrying.\n' "$backup" >&2
    fi
  fi
  if [[ -n $stage ]]; then rm -rf -- "$stage"; fi
  exit "$status"
}

upgrade_csv_limits() (
  [[ ! -L $pool ]] || return 0
  local updated
  updated=$(mktemp "${pool%/*}/.credena-limits.XXXXXX")
  trap 'rm -f -- "$updated"' EXIT
  sed -e 's/^php_admin_value\[upload_max_filesize\] = 32M$/php_admin_value[upload_max_filesize] = 512M/' \
    -e 's/^php_admin_value\[post_max_size\] = 34M$/php_admin_value[post_max_size] = 520M/' \
    -e 's/^php_admin_value\[memory_limit\] = 256M$/php_value[memory_limit] = 256M/' "$pool" > "$updated"
  if cmp -s -- "$pool" "$updated"; then
    return 0
  fi
  if ! grep -Eq '^[[:space:]]*php_(admin_)?value\[max_input_time\][[:space:]]*=' "$updated"; then
    printf '\nphp_admin_value[max_input_time] = 600\n' >> "$updated"
  fi
  cp -p -- "$pool" "$backup/credena-fpm.conf"
  chown --reference="$pool" "$updated"
  chmod --reference="$pool" "$updated"
  mv -fT -- "$updated" "$pool"
  "$PHP_FPM_BIN/php-fpm$php_version" -t
)

pause_web_requests() {
  local pids pid deadline=$((SECONDS + 60))
  pids=$(ps -eo pid=,args= | awk '$2 == "php-fpm:" && $3 == "pool" && $4 == "credena" { print $1 }')
  mv -fT -- "$stage/maintenance.php" "$APP_DIR/public/index.php"
  systemctl reload "$fpm_service"
  for pid in $pids; do
    while kill -0 "$pid" 2>/dev/null; do
      ((SECONDS < deadline)) || fail 'Active Credena requests did not finish. Retry after they complete.'
      sleep .2
    done
  done
}

migrate_database() {
  local mysql_socket
  # Use the configured PDO connection to identify the local installer database.
  # shellcheck disable=SC2016
  mysql_socket=$(as_credena "$php_cli" -r '
    require $argv[1] . "/bootstrap/database.php";
    if ($driver === "mysql" && $database === "credena" && $host === "127.0.0.1" && envi("DB_USERNAME") === "credena") {
        echo $pdo->query("SELECT @@socket")->fetchColumn();
    }
  ' "$APP_DIR")
  if [[ -n $mysql_socket ]]; then
    # Run the standalone migration entry point from the trusted checkout. It
    # opens the local socket directly before loading any application packages.
    env -i PATH="$SYSTEM_PATH" "$php_cli" "$source_dir/bin/install-db.php" --upgrade --mysql-local-admin "$mysql_socket"
  else
    as_credena "$php_cli" "$APP_DIR/bin/install-db.php" --upgrade
  fi
}

main() (
  if [[ ${1:-} == --help || ${1:-} == -h ]]; then
    printf 'Usage: sudo bash upgrade.sh\nUpgrades /opt/credena. Fetches the latest source when run outside a checkout.\n'
    return
  fi
  [[ $# == 0 ]] || fail 'Unknown arguments. Use --help.'
  [[ $EUID == 0 && -d /run/systemd/system ]] || fail 'Run as root on the installed systemd VPS.'

  local source_dir stage='' backup='' phase='' fpm_service php_cli pool php_version entry composer
  local -a files=(app bin bootstrap composer.json composer.lock database public resources routes)
  local -a payload=("${files[@]}" vendor)
  local -a pools=()
  source_dir=''
  if [[ -n ${BASH_SOURCE[0]:-} ]]; then
    source_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)
  fi
  if [[ -z $source_dir || $source_dir == "$APP_DIR" || $source_dir == "$APP_DIR/"* ||
        ! -f $source_dir/composer.lock || ! -f $source_dir/deploy/cron.sh || ! -d $source_dir/database/migrations ]]; then
    from_temporary_checkout
    return
  fi
  # shellcheck source=deploy/cron.sh
  source "$source_dir/deploy/cron.sh"
  # shellcheck source=deploy/php-extensions.sh
  source "$source_dir/deploy/php-extensions.sh"
  exec 9>"$INSTALL_LOCK"
  flock -n 9 || fail 'A Credena installation or upgrade is already running.'

  [[ -d $APP_DIR && ! -L $APP_DIR && -f $APP_DIR/.env && -d $APP_DIR/var && -S $FPM_SOCKET ]] ||
    fail "Could not find the installed Credena application and PHP-FPM socket at $APP_DIR and $FPM_SOCKET."
  if ! getent passwd credena >/dev/null || ! getent group credena >/dev/null; then
    fail 'The credena system account is missing.'
  fi
  for entry in "${payload[@]}"; do
    [[ -e $APP_DIR/$entry && ! -L $APP_DIR/$entry ]] || fail "The installed $entry is missing or a symbolic link."
  done
  [[ -f $APP_DIR/public/index.php && ! -L $APP_DIR/public/index.php ]] || fail 'The installed front controller is missing.'
  for pool in "$PHP_CONFIG"/*/fpm/pool.d/credena.conf; do
    if [[ -f $pool ]] && grep -Eq '^[[:space:]]*listen[[:space:]]*=[[:space:]]*/run/php/credena\.sock[[:space:]]*$' "$pool"; then
      pools+=("$pool")
    fi
  done
  ((${#pools[@]} == 1)) || fail 'Could not identify a single installed Credena PHP-FPM pool.'
  pool=${pools[0]}
  php_version=${pool#"$PHP_CONFIG/"}
  php_version=${php_version%%/*}
  php_cli=$PHP_BIN/php$php_version
  fpm_service=php$php_version-fpm.service
  if [[ ! -x $php_cli ]] || ! systemctl is-active --quiet "$fpm_service"; then
    fail "The installed PHP $php_version CLI or active FPM service is missing."
  fi
  composer=$(command -v composer) || fail 'Composer is required.'
  ensure_native_php_extensions "$php_version" "$php_cli" "$PHP_FPM_BIN/php-fpm$php_version" "$PHP_CONFIG"

  phase='staging the updated application'
  trap cleanup_upgrade EXIT
  trap 'exit 130' INT
  trap 'exit 143' TERM
  stage=$(mktemp -d "${APP_DIR%/*}/.credena-upgrade.XXXXXX")
  cp -R -- "${files[@]/#/$source_dir/}" "$stage/"
  rm -f -- "$stage/public/assets/"{tabler.min.js,tabler.min.css}
  chown -Rh credena:credena "$stage"
  (
    cd -- "$stage"
    as_credena "$php_cli" "$composer" install --no-dev --optimize-autoloader --no-interaction
    as_credena "$php_cli" "$composer" check-platform-reqs --no-dev
  )
  chown -Rh root:credena "$stage"
  chmod -R g+rX,o-rwx "$stage"
  chmod -R a+rX "$stage/public"
  mv -- "$stage/public/index.php" "$stage/index.php.next"

  phase='pausing Credena'
  as_credena touch -- "$APP_DIR/var/monitor.lock" "$APP_DIR/var/monthly-reports.lock"
  exec 8<"$APP_DIR/var/monitor.lock"
  flock -w 60 8 || fail 'Monitoring is still running. Retry after the current run finishes.'
  exec 7<"$APP_DIR/var/monthly-reports.lock"
  flock -w 60 7 || fail 'Monthly reports are still running. Retry after the current job finishes.'
  backup=$(mktemp -d "${APP_DIR%/*}/.credena-previous.XXXXXX")
  cat > "$stage/public/index.php" <<'PHP'
<?php
http_response_code(503);
header('Retry-After: 60');
header('Cache-Control: no-store');
echo 'Credena is being upgraded. Please try again shortly.';
PHP
  chmod 0644 "$stage/public/index.php"
  cp -p -- "$stage/public/index.php" "$stage/maintenance.php"
  cp -p -- "$APP_DIR/public/index.php" "$backup/index.php"
  pause_web_requests

  phase='publishing the staged application'
  for entry in "${payload[@]}"; do
    mv -T -- "$APP_DIR/$entry" "$backup/$entry"
    mv -T -- "$stage/$entry" "$APP_DIR/$entry"
  done

  phase='applying database migrations'
  migrate_database
  phase='configuring PHP-FPM upload limits'
  upgrade_csv_limits
  phase='refreshing the application'
  as_credena rm -rf -- "$APP_DIR/var/twig"
  mv -fT -- "$stage/index.php.next" "$APP_DIR/public/index.php"
  systemctl reload "$fpm_service"
  phase='installing missing cron schedules'
  schedule_credena_crons
  mv -fT -- "$backup/index.php" "$backup/public/index.php"
  printf 'Credena upgraded at %s. Previous application files: %s\n' "$APP_DIR" "$backup"
)

if [[ ${BASH_SOURCE[0]:-} == "$0" || -z ${BASH_SOURCE[0]:-} ]]; then main "$@"; fi
