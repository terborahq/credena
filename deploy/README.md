# Install Credena on a VPS

Clone Credena and run the installer from the checkout with an interactive terminal.

```sh
git clone https://github.com/terborahq/credena.git
cd credena
sudo bash deploy/install.sh
```

Use a dedicated DNS name such as `abuse.example.com`. Point its A and any AAAA records at the VPS and allow inbound TCP 80 and 443 for Caddy's public HTTPS. The installer leaves firewall settings to the VPS operator.

| Mode | Prerequisites and behavior |
| --- | --- |
| New VPS | Debian 13, Ubuntu 24.04 or Ubuntu 26.04 with systemd. Installs Caddy, Composer, PHP-FPM and PHP extensions from the configured package repositories. Uses an SQLite database under `/opt/credena/var`. |
| Alongside Namingo Registrar | Debian or Ubuntu with the existing Caddy service using `/etc/caddy/Caddyfile`, Composer 2, and an active PHP-FPM service. Choose a running PHP version at the prompt. Uses a separate `credena` database and local account when MariaDB and its PHP driver are available. Otherwise uses SQLite when its driver is enabled. This mode uses the installed packages. |

Credena needs PHP 8.3+ in the PHP 8 series, including `intl`, `mbstring`, `openssl`, `xmlwriter`, `pdo`, and the selected database extension. The corresponding Debian and Ubuntu packages include `php<VERSION>-intl`, `php<VERSION>-mbstring`, `php<VERSION>-xml`, and either `php<VERSION>-mysql` or `php<VERSION>-sqlite3`. Enable the extensions in both CLI and FPM. MariaDB provisioning uses local root socket access and a separate account that connects over loopback TCP.

The installer deploys to `/opt/credena`, creates the administrator interactively, and adds a dedicated PHP-FPM pool. In alongside mode, enter matching IPs at the bind prompt if the Registrar site uses an explicit Caddy `bind` directive. The installer backs up `/etc/caddy/Caddyfile`, appends a marked Credena block, validates the full configuration including imports, and reloads Caddy. If the reload fails, it restores the original file unless it detects a concurrent edit. The backup path appears in the installer output.

Open `https://<hostname>/login` once Caddy has issued the certificate. Set the SMTP options in `/opt/credena/.env` for self-registration and password reset. Back up that file, any SQLite data under `/opt/credena/var`, or the separate MariaDB database if selected.

This installer is for a fresh Credena deployment. If provisioning reached `/opt/credena` before an error, the installer retains the application and its data for recovery. Check the installer output and the Caddy and PHP-FPM journals before resuming configuration.
