# shellcheck shell=bash
# Shared by the installer and upgrader after locating the trusted checkout.
MONITOR_CRONTAB=/etc/cron.d/credena-monitor
MONTHLY_CRONTAB=/etc/cron.d/credena-monthly-reports

cron_exists() {
  [[ -e $1 || -L $1 ]]
}

publish_cron_if_missing() (
  local destination=$1 schedule=$2 worker=$3 log=$4 staged
  if cron_exists "$destination"; then return 0; fi
  staged=$(mktemp -- "${destination%/*}/.${destination##*/}.XXXXXX")
  trap 'rm -f -- "$staged"' EXIT
  printf '# Credena %s\n%s credena umask 027; %s %s/bin/%s.php >> %s/var/%s.log 2>&1\n' \
    "$worker" "$schedule" "$php_cli" "$APP_DIR" "$worker" "$APP_DIR" "$log" > "$staged"
  chown root:root "$staged"
  chmod 0644 "$staged"
  if ! ln -T -- "$staged" "$destination" && ! cron_exists "$destination"; then
    fail "Could not publish $destination."
  fi
)

schedule_credena_crons() {
  if cron_exists "$MONITOR_CRONTAB" && cron_exists "$MONTHLY_CRONTAB"; then return 0; fi
  if ! systemctl cat cron.service >/dev/null 2>&1; then
    DEBIAN_FRONTEND=noninteractive apt-get install -y cron
  fi
  systemctl enable --now cron.service
  publish_cron_if_missing "$MONITOR_CRONTAB" '17 * * * *' monitor monitor
  publish_cron_if_missing "$MONTHLY_CRONTAB" '35 15 1 * *' monthly-reports monthly-reports
}
