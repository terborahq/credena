# Install Credena on a VPS

Run the installer from an interactive terminal on the VPS.

```sh
sudo bash -o pipefail -c 'curl -fsSL https://raw.githubusercontent.com/terborahq/credena/main/deploy/install.sh | bash'
```

The installer fetches Credena into a temporary directory and removes it when finished. It clones with Git when available and downloads the source archive otherwise. You can also run `sudo bash install.sh` if you already have the script.

Use a dedicated DNS name such as `abuse.example.com`. Point its A and any AAAA records at the VPS and allow inbound TCP 80 and 443 for Caddy's public HTTPS. The installer leaves firewall settings to the VPS operator.

| Mode | Prerequisites and behavior |
| --- | --- |
| New VPS | Debian 13, Ubuntu 24.04 or Ubuntu 26.04 with systemd. Installs the latest stable Caddy package from [Caddy’s official APT repository](https://caddyserver.com/docs/install#debian-ubuntu-raspbian), Composer from the OS repositories, the PHP packages and database server for the selected backend, DejaVu Sans for PDF reports, and the cron package with PHP CLI cURL and Swoole. |
| Alongside Namingo Registrar | Debian or Ubuntu with the existing Caddy service using `/etc/caddy/Caddyfile`, Composer 2, and an active PHP-FPM 8.4 or newer service in the PHP 8 series. Choose a running PHP version at the prompt. The selected database backend and PHP extension must already be available. Install the `cron` package and enable cURL and Swoole 6.3 or newer in the selected PHP CLI. |

New VPS mode uses the same [signed Sury PHP archive](https://packages.sury.org/) for all three supported distributions, each with its own suite.

| OS | PHP | Package source |
| --- | --- | --- |
| Debian 13 | 8.4 | Sury `trixie` |
| Ubuntu 26.04 | 8.5 | Sury `resolute` |
| Ubuntu 24.04 | 8.4 | Sury `noble` |

## Database selection

Both modes ask you to choose a database backend. SQLite is the default.

| Backend | New VPS setup | Alongside prerequisites |
| --- | --- | --- |
| SQLite | Installs `php<VERSION>-sqlite3` and initializes `/opt/credena/var/credena.sqlite`. | SQLite extension enabled in PHP CLI and FPM. |
| MariaDB / MySQL | Installs and starts MariaDB with `php<VERSION>-mysql`. Creates a separate `credena` database and user. | Running local MariaDB or MySQL, its client, the PHP driver in CLI and FPM, and local root socket access. |
| PostgreSQL | Installs and starts PostgreSQL with `php<VERSION>-pgsql`. Creates a separate `credena` database and login role. | Running local PostgreSQL, `psql`, the PHP driver in CLI and FPM, and local administration as the `postgres` OS user. |

For server databases, Credena generates a password and connects over loopback TCP. Choose an installation where the `credena` database and account names are available. Credena also needs PHP 8.4+ in the PHP 8 series with `ctype`, `intl`, `mbstring`, `openssl`, `xmlwriter`, `zlib`, and `pdo` in both CLI and FPM. The installer and upgrader check native `ctype` and `mbstring`, enable installed modules where needed, and install the matching PHP package only when its module configuration is missing.

Choose the administrator’s sign-in email before confirming the installation, or accept `admin@<hostname>`. After confirmation, the installer creates the `admin` account with a generated password, copies Credena to `/opt/credena`, and adds a dedicated PHP-FPM pool. The output includes the email and password for the first sign-in. In alongside mode, enter matching IPs at the bind prompt if the Registrar site uses an explicit Caddy `bind` directive. The installer backs up `/etc/caddy/Caddyfile`, appends a marked Credena block, validates the full configuration including imports, and reloads Caddy. If the reload fails, it restores the original file unless it detects a concurrent edit. The backup path appears in the installer output.

Open `https://<hostname>/login` once Caddy has issued the certificate. Set the SMTP options in `/opt/credena/.env` for self-registration, password reset and monthly reports. Back up that file and your selected SQLite, MariaDB/MySQL, or PostgreSQL database.

This installer is for a fresh Credena deployment. To retry an interrupted install where Caddy is already running and `/opt/credena` has yet to be created, choose **Reuse existing Caddy**. If service configuration fails after publishing `/opt/credena`, the installer reports the failed step, prints the admin credentials, and retains the application and its data for recovery. Check the installer output and the Caddy and PHP-FPM journals before resuming configuration.

## Upgrade an installer-managed deployment

Back up `/opt/credena/.env` and the database named there before upgrading. For a live SQLite database, use SQLite's online backup command or take it offline before copying the database files.

Run the upgrader on the VPS.

```sh
sudo bash -o pipefail -c 'curl -fsSL https://raw.githubusercontent.com/terborahq/credena/main/deploy/upgrade.sh | bash'
```

The upgrader fetches the latest Credena source into a temporary directory and removes it when finished. You can also run `sudo bash upgrade.sh` if you already have the script.

The script stages Composer dependencies before putting the panel into maintenance mode. It waits for the monitoring and monthly reporting jobs, updates the application files, and runs any pending migrations for the database in `.env`. For MariaDB/MySQL created by the installer, it uses local root socket administration so the runtime account keeps its limited permissions.

The script reuses the PHP-FPM pool, Caddy site and existing system cron files. It adds the hourly monitoring and monthly report schedules if their files are missing. It preserves `.env` and runtime data in `var/`, including the default SQLite database, sessions, and monitoring data. The generated Twig cache is cleared. Expect a brief panel outage while the script reloads the installed PHP-FPM service and applies the migrations.

The script prints the path to the previous application files on success. If deployment fails after entering maintenance, it attempts to restore those files. Applied database migrations remain in place. Review the failure and rerun the upgrade to finish any pending migrations.

Add schema changes as new numbered SQL files in `database/migrations/`. Fresh installs and upgrades run them in filename order and record each successful file in `schema_migrations`. Use additive changes compatible with the previous release. MariaDB/MySQL can commit DDL before a whole migration completes, so write those migrations to resume safely after a failed statement.

## Large CSV uploads

The installer sets a 512 MiB upload limit and the upgrader updates the previous installer defaults. For a customized pool or manual deployment, apply these settings in the Credena PHP-FPM pool and reload PHP-FPM.

```ini
php_admin_value[upload_max_filesize] = 512M
php_admin_value[post_max_size] = 520M
php_admin_value[max_input_time] = 600
php_value[memory_limit] = 256M
```

Use `php_value` for the pool's default memory limit so the import handler can raise its own limit to 2 GiB. Credena reads the uploaded file in batches. Allow temporary upload space on the server and configure any reverse-proxy body limit to allow the multipart request.

## Monitoring cron

Both modes enable `cron.service` and create `/etc/cron.d/credena-monitor`. The job runs hourly at minute 17 as the `credena` user and writes to `/opt/credena/var/monitor.log`. Import the monitored inventory in **Settings** and configure the feeds in `/opt/credena/.env` to begin checks. The [monitoring setup instructions](../README.md#schedule-the-monitoring-cron) cover existing installations and schedule changes.

## Monthly report cron

The installer and upgrader create `/etc/cron.d/credena-monthly-reports` if it is missing. For a manual deployment, enable `cron.service` and add this line to that file as `root:root` with mode `0644`. Substitute the installed PHP version and application path as needed.

```cron
35 15 1 * * credena umask 027; /usr/bin/php8.4 /opt/credena/bin/monthly-reports.php >> /opt/credena/var/monthly-reports.log 2>&1
```

The job archives the previous complete UTC month. Set `MAIL_DRIVER=smtp` and configure the existing mail settings to deliver the reports. Use the [monthly reporting command](../README.md#monthly-reports) to retry a failed delivery or issue an earlier period.

## Manual Caddy configuration

If you install Credena manually, install Caddy from its [official stable repository](https://caddyserver.com/docs/install#debian-ubuntu-raspbian). Add a site block using your hostname, Credena's public directory and the socket for your PHP-FPM pool.

```caddyfile
abuse.example.com {
    root * /opt/credena/public
    php_fastcgi unix//run/php/credena.sock {
        env HTTPS on
    }
    encode zstd gzip
    file_server
    header {
        -Server
        Strict-Transport-Security "max-age=31536000"
    }
}
```

Back up `/etc/caddy/Caddyfile` before editing it. Validate the complete file before reloading Caddy.

```sh
sudo caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile
sudo systemctl reload caddy
```
