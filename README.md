# Credena

Credena is a self-hosted Tabler panel for DNS abuse case management at registries and registrars. It uses the Slim, Twig and Pinga Auth skeleton from [Foundry](https://github.com/terborahq/foundry) and follows the horizontal layout used by [Namingo Reseller](https://github.com/getnamingo/reseller).

## Install

Use the [interactive Caddy installer](deploy/README.md) on a new VPS or an existing Namingo Registrar server. The new VPS mode installs the latest stable Caddy package from Caddy’s official repository.

```sh
sudo bash -o pipefail -c 'curl -fsSL https://raw.githubusercontent.com/terborahq/credena/main/deploy/install.sh | bash'
```

### Manual setup

**Requirements:** PHP 8.4 or newer in the PHP 8 series, Composer 2, PHP extensions `ctype`, `intl`, `mbstring`, `openssl`, `xmlwriter`, `zlib`, and the PDO extension for your database. Credena ships with schemas for SQLite, MySQL/MariaDB and PostgreSQL. For MySQL/MariaDB or PostgreSQL, create an empty database and grant the application database user permission to install its schema.

```sh
composer install --no-dev --optimize-autoloader
cp env-sample .env
php bin/install-db.php
php bin/create-admin-user.php admin@example.com admin
```

The Composer install copies the pinned Tabler CSS and JavaScript into `public/assets`. The administrator command prompts for a password. The database installer is intended for an empty database.

For quick local evaluation, leave `DB_DRIVER=sqlite` and set the following in `.env` before starting the development server.

```dotenv
APP_ENV=local
APP_URL=http://localhost:8080
APP_DOMAIN=localhost
ALLOW_INSECURE_LOCAL=true
```

```sh
php -S localhost:8080 -t public bin/router.php
```

Open [http://localhost:8080](http://localhost:8080) and sign in with the administrator you created.

For a manual deployment, set `APP_URL` to the public HTTPS origin and `APP_DOMAIN` to its hostname. Use a dedicated Caddy site with **`public/` as the document root** and point Caddy's `php_fastcgi` directive at your PHP-FPM socket. The [deployment guide](deploy/README.md#manual-caddy-configuration) has a site block you can adapt. Keep `.env`, the database and `var/` outside the document root. The PHP process needs write access to `var/` for sessions, Twig cache and the default SQLite database.

### Email and accounts

Set `MAIL_DRIVER=smtp` and configure the SMTP settings in `.env` to enable verification, password reset and [monthly report emails](#monthly-reports). Use `tls` for STARTTLS or `ssl` for implicit TLS. A trusted local relay may use an empty encryption setting. Without SMTP, administrators can create verified accounts and set passwords directly. Set `ALLOW_REGISTRATION=false` to keep account creation administrator-only.

Self-registered users verify their address and await approval. Administrators can create accounts, review pending users, assign roles, suspend access, update another user’s email, set a new password and clear a lost sign-in method. Approved analysts and administrators work in the same case queue. The installation serves one team. Only administrators can manage users.

In **Settings → Users**, an administrator can record a registrar IANA ID for each account. Contacts from the same registrar can share an ID. This value identifies the account in profiles and signed reports. Users can edit their own **Report signature** under **Profile**, with a display name, role or team, and optional work contact.

Authenticator apps are supported. To enable passkeys, set `WEB_AUTHN_ENABLED=true`, configure `APP_URL` and `APP_DOMAIN`, and set `WEBAUTHN_DUMMY_SECRET` to a random value such as the output of `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`.

## Public abuse reporting

Run the normal database upgrade, then set `ABUSE_OPERATOR_NAME` in `.env` to the name of the registrar or registry operator that receives the reports. Link to `https://<hostname>/abuse` from the operator's public website. The form accepts domain names, a category, actionable evidence and a contact email. Submissions open unassigned **Public abuse report** cases. The original submission and reporter's email are available on the case overview to signed-in staff.

After submission, the receipt lists the operator, reported domains, UTC submission date and case reference. With `MAIL_DRIVER=smtp`, Credena sends the same receipt using the existing mail settings. `ABUSE_CONTACT_EMAIL` optionally publishes an alternative abuse mailbox and sends it a notification containing a link to the internal case. The on-screen receipt remains available if email delivery fails.

The form uses a same-origin ALTCHA widget and verifies a short-lived, single-use challenge on the server. Rate limits apply to challenges, submissions and receipt emails. Credena bundles the [ALTCHA 3.8.0 widget](https://github.com/altcha-org/altcha/tree/v3.8.0) and its [MIT notice](licenses/altcha-widget-mit.txt).

## Monitored domains

In **Settings**, upload a UTF-8 domain inventory for your registry or registrar. Use one domain per line or a `domain` column in a file with headers. Commas, semicolons, and tabs are supported. The optional headers are `tld`, `registrar_iana_id` and `status`. Leave any optional value blank if it is unavailable.

```csv
domain,tld,registrar_iana_id,status
one.example,example,1234,active
two.example,example,,serverHold
```

A successful import activates the CSV inventory, adds new names and fills empty fields on existing names. Imports preserve existing names and populated fields. Domain names and TLDs are normalized to ASCII DNS form. A supplied TLD must match the domain's final label. **Settings → Inspect inventory** shows the imported metadata. Feed matches appear in **Cases**.

Credena keeps the CSV inventory available when you switch sources. Registrar JSON API integration is planned.

### Registry zone inventories

Select **ICANN CZDS** or **AXFR zone access** under **Settings**. The hourly monitoring worker imports the selected zones on its next run and refreshes the active source daily. It caches the downloaded zones in the private `var/zones/` directory and imports delegated names from their NS records. A failed download or import preserves the last successful inventory for that source. Check the monitoring log for any failed refreshes.

#### ICANN CZDS

Request and obtain access to each TLD in [ICANN CZDS](https://czds.icann.org/). Enter the approved TLDs and your ICANN account email and password, then select **Use registry CZDS**. The worker uses the official ICANN API over HTTPS and requires outbound IPv4 connectivity. It reuses validated downloads for 24 hours, including when another TLD needs a retry. The password is encrypted in the database. Keep the private `var/czds.key` file with instance backups to retain access to the saved password after a restore.

#### AXFR zone access

After the normal database upgrade, enter the authoritative DNS server’s IPv4 or IPv6 address and the zones to monitor under **Settings → AXFR zone access**. Allow zone transfers on TCP port 53 from Credena’s outgoing IP. Settings shows the address Caddy reports for the current request when available. Use the public egress address if NAT changes the source address seen by the DNS server.

Select **Use AXFR** to queue the initial import. For a separately delegated subzone, enter that zone as well.

## Upgrade an existing installation

If you used the VPS installer, back up your database and `/opt/credena/.env`, then run the upgrader on the VPS.

```sh
sudo bash -o pipefail -c 'curl -fsSL https://raw.githubusercontent.com/terborahq/credena/main/deploy/upgrade.sh | bash'
```

The upgrader builds the locked Composer dependencies, applies pending database migrations, and retains the previous application files. It uses the installed PHP version and database configuration. See the [deployment guide](deploy/README.md#upgrade-an-installer-managed-deployment) for the maintenance window and recovery behavior.

For a manual deployment, take Credena offline and pause its monitoring job, update the application files, then run the following from the installation directory with its existing `.env`. Use the application account for SQLite and a schema owner or account with DDL privileges for PostgreSQL or MariaDB/MySQL.

```sh
composer install --no-dev --optimize-autoloader
php bin/install-db.php --upgrade
```

Clear the generated `var/twig` cache and reload PHP-FPM before resuming service. The VPS installer and upgrader configure [CSV uploads up to 512 MiB](deploy/README.md#large-csv-uploads). The import handler has a 2 GiB PHP memory ceiling.

## Monitoring worker

The monitor uses the PHP CLI with Swoole 6.3 or newer and cURL for downloaded feeds. On supported Sury installations the packages are `php<VERSION>-swoole` and `php<VERSION>-curl`. Check the selected CLI binary with `php --ri swoole` and `php --ri curl`.

1. Import the registrar inventory from **Settings** and upgrade the database if this is an existing installation.
2. Configure one or more feeds below. Only configured feeds run.
3. Run the monitor as the application user and check **Settings → Feeds**. The command below uses PHP 8.4 as an example.

```sh
sudo -u credena /usr/bin/php8.4 /opt/credena/bin/monitor.php
```

### Schedule the monitoring cron

The VPS installer creates `/etc/cron.d/credena-monitor` and enables `cron.service`. For an existing or manual deployment, install your versioned PHP CLI extensions and the `cron` package, then create or edit that file.

```sh
sudo apt install cron php8.4-swoole php8.4-curl
sudo systemctl enable --now cron.service
sudoedit /etc/cron.d/credena-monitor
```

Use this system crontab entry, substituting your installed PHP version and application path where needed.

```cron
17 * * * * credena umask 027; /usr/bin/php8.4 /opt/credena/bin/monitor.php >> /opt/credena/var/monitor.log 2>&1
```

Ensure the file is owned by `root:root` with mode `0644` and ends with a newline. Keep one schedule for the worker. If you previously scheduled it in the `credena` user's crontab, remove that entry when adding the system cron file.

Start with **hourly at minute 17**. Use `*/15` in the minute field for 15-minute URLhaus checks when your inventory, runtime and provider limits permit it. Each downloaded feed keeps its own refresh interval. Check **Settings → Feeds** for results or inspect `/opt/credena/var/monitor.log` for command output.

`MONITOR_CONCURRENCY` controls the number of simultaneous lookups per feed, from 1 to 128 with a default of 16. A local lock prevents overlapping invocations. Runs report successful checks and failures; a partial or failed run exits nonzero. A repeated match updates its sighting in the existing case. Closed cases retain their status.

### SURBL Malware

Obtain an authorized SURBL Multi access method from [SURBL's data feed service](https://www.surbl.org/data-feed). Use a licensed local DNS mirror or an approved private resolver that serves the Multi A-record bitmask and accepts DNS over TCP. In `.env`, set `SURBL_MW_ZONE` to the lookup zone and `SURBL_MW_RESOLVER` to the resolver's IP address. Set `SURBL_MW_PORT` if it differs from 53. For private zones and sensitive inventory, use a local resolver or a private network to the approved resolver.

The SURBL MW module checks the malware bit in Multi DNS A responses and records the feed, evidence, and first and latest observation times. SURBL MW provides domain-level evidence.

### SURBL ABUSE

Set `SURBL_ABUSE_ZONE` and `SURBL_ABUSE_RESOLVER` using an authorized SURBL Multi zone and resolver. Set `SURBL_ABUSE_PORT` if the resolver uses a port other than 53. The separate feed records the ABUSE bit as a lead under **Other security threat**. Correlate the lead with other DNS abuse indicators and corroborate it with message or mail-gateway evidence before classifying it as **Spam as a delivery vector**. [SURBL lists and return codes](https://www.surbl.org/lists#ab)

### Spamhaus Domain Blocklist

To enable the Spamhaus DBL module, obtain a DQS subscription with DBL access that covers your monitoring use. Set `SPAMHAUS_DQS_KEY` and `SPAMHAUS_DBL_RESOLVER` in `.env`. Set `SPAMHAUS_DBL_PORT` if your resolver uses a port other than 53. The resolver must accept DNS over TCP. Keep it on a trusted private network and protect its DNS logs because the key is part of each DNS query. See [Spamhaus DQS access and authentication](https://docs.spamhaus.com/datasets/docs/source/70-access-methods/data-query-service/020-dqs-auth.html).

Credena opens cases for the DBL phishing, malware and botnet codes, including those for abused legitimate domains. Set `SPAMHAUS_DBL_SPAM_SIGNALS=true` to also record spam and spammed redirector codes as leads under **Other security threat** for corroboration with delivery evidence. The feed records the matched domain and return codes. [See the Spamhaus DBL return codes](https://www.spamhaus.org/blocklists/domain-blocklist/).

### URLAbuse Domain Blocklist

Set `URLABUSE_DBL_ENABLED=true` in `.env` to check each domain in your active inventory against the [URLAbuse public HTTPS lookup](https://dbl.urlabuse.com/). The lookup requires no username or password. Each match opens an **Other security threat** case and preserves the reported target when available. The API reports domain listings, so sightings use the domain as evidence. An explicit negative result can clear a previous sighting.

Review the [URLAbuse terms](https://urlabuse.com/terms.html) before enabling the feed. URLAbuse requires NetSSR membership for commercial use covered by its new licence from 1 January 2027.

### Downloaded feeds

Enable the PHP cURL extension in the CLI used by the monitor. The worker downloads the feeds over HTTPS, caches validated feed data under `var/feeds/`, and checks the exact URL hostname or its closest monitored parent. Cases retain the reported URL and the snapshot's download time. A failed refresh keeps the previous snapshot on disk and records a failed run. It retries at the next refresh interval.

| Feed | Server configuration | Refresh interval |
| --- | --- | --- |
| OpenPhish Community | Set `OPENPHISH_COMMUNITY_ENABLED=true` for permitted use. Obtain written consent from OpenPhish for organizational business use. [OpenPhish terms](https://openphish.com/terms.html) | 12 hours |
| URLhaus Active Malware | Set `URLHAUS_AUTH_KEY` to an authorized key. Credena uses the active `online.csv` export for current malware cases. Check which API plan covers your deployment. [URLhaus API](https://urlhaus.abuse.ch/api/) | 15 minutes |
| PhishTank Online Verified | Set `PHISHTANK_APP_KEY` to your application key. Optionally set `PHISHTANK_USERNAME` for the descriptive User-Agent. [PhishTank developer information](https://phishtank.org/developer_info.php) | 1 hour |
| NetAPI Compromised Domains | Set `NETAPI_ENABLED=true`. The public JSON Lines export includes the provider's classification, evidence when supplied, and listing dates. [NetAPI CC BY 4.0 feed](https://netapi.com/compromised-urls/) | 12 hours |

The intervals apply whenever the monitor runs. Schedule it at least every 15 minutes to use the default URLhaus interval. Keep download credentials in `.env` and restrict access to the cache directory.

NetAPI records domain-level listings. Credena matches the listed name to the inventory and copies the provider's evidence into the internal case note, timeline, and domain sighting. Listings based on related phishing infrastructure remain suspected, and sinkhole listings are identified in the note.

### Additional feed modules

Modules that supply complete HTTP or HTTPS URLs can store each URL exactly as received. Credena displays observed URLs as plain text.

To add a feed, place a trusted PHP file in `bin/feeds/` whose filename is a stable lowercase ID, such as `example-mw.php`. Return an implementation of `App\Monitoring\Feed` for per-domain queries or an implementation of `App\Monitoring\CachedFeed` for downloaded data. The provided `UrlFeed` class handles text and CSV URL lists. Keep configuration in the environment and defer I/O until `check()` or `snapshot()`. For per-domain feeds the runner clones one instance per coroutine, passes in one inventory domain at a time, and persists the returned `Sighting` objects. Return an empty list for a successful lookup with no match. Throw for a failed lookup or use `FeedAccessDenied` for a rejected subscription or blocked feed. Both the worker and the panel discover the same modules. Keep the code directory writable only by deployment administrators.

A per-domain module may implement `App\Monitoring\CompleteDomainFeed` if a successful check reports every current sighting in the categories it tracks. The worker can then record that a previously observed listing is absent. Throw on lookup and access failures so they remain separate from successful checks.

## PDF reports

The Reports tab exports PDFs for an inclusive UTC period or the current open and pending queue. Filter by exact domains, TLD, and assignment. Approved users can report on the shared case queue, and administrators can select any assignee. Period reports include discoveries, actions, and feed sightings within the selected period, alongside current case status and domain assessment. Scope-wide monitoring coverage is displayed when monitoring runs have recorded it. See the [ICANN Specification 11(3)(b) reporting advisory](https://www.icann.org/en/contracted-parties/advisories/documents/advisory-new-gtld-registry-agreement-specification-11-3b-08-06-2017-en).

Install `fonts-dejavu-core` to embed DejaVu Sans and preserve supported Unicode characters in PDF output. The installer includes it for new VPS deployments.

### Audit archive

After running the [database upgrade](#upgrade-an-existing-installation), open **Reports → Audit archive**. An administrator can issue both a PDF and CSV for one TLD and an inclusive UTC date range, including a period with zero findings. Approved workspace users can download the saved files. Issuing the same TLD and dates opens the latest archived version. To replace figures or assessments for that period, open its latest version and issue a correction with a reason. Credena saves the correction as a new version linked to its predecessor.

The archive stores the issued files and their SHA-256 checksums in the database. Each version keeps the figures, case status and assessment captured when it was issued. The CSV ties findings to case references, sighting IDs, recorded monitoring runs and action IDs. It also lists runs that finished in the selected TLD and period where coverage records identify that scope. A unique finding groups discoveries and sightings by domain and abuse category. Sighting records and positive feed-run observations have separate counts. A case with only a follow-up action in the period appears in the action history.

Panel exports include the signed-in user's report signature and registrar ID when set. Period PDFs and manually issued audit reports also accept an optional period note. Each archived version keeps the signature, registrar ID and note captured at issuance. Monthly personal reports use the recipient's report signature. Automated workspace and TLD reports identify the monthly job as their issuer.

Exact feed-run observation history starts after the migration. Older sightings can supply their stored first and latest dates and the latest known run when available. Back up the database to retain issued versions and their artifacts.

The application user can also issue a period from CLI. Supply the TLD and inclusive UTC dates.

```sh
php bin/archive-report.php example 2026-11-01 2026-11-30
```

### Monthly reports

The job runs on the first day of each month at 15:35 in the server's cron timezone and covers the previous complete UTC calendar month. It archives the workspace PDF and CSV and a separate pair for each TLD in the current inventory, registry configuration or that month's monitoring and cases. It issues reports even for periods with zero findings. Find these copies under **Reports → Audit archive**.

Every active, verified and approved account receives its own PDF and CSV, scoped to cases assigned to that user when the report is generated. Administrators also receive the archived workspace report in a separate email. Credena uses each account's current email address and the same SMTP settings as account emails. With SMTP disabled, the job still issues the archive files.

The [VPS installer and upgrader](deploy/README.md#monthly-report-cron) add the schedule. Check `/opt/credena/var/monthly-reports.log` for results. To retry failed deliveries or issue a past month, run the job as the application user, supplying `YYYY-MM` when needed. It reuses archived copies and skips emails already accepted by SMTP for that month and account.

```sh
sudo -u credena /usr/bin/php8.4 /opt/credena/bin/monthly-reports.php 2026-11
```

## Cases and evidence

1. Open a case with one or more domain names, a category, a priority and an optional note, discovery time and assignee. Credena normalizes internationalized domains to their ASCII DNS form.
2. Open a domain in the case to add time-stamped snapshots of DNS, registrar and abuse-contact details, hosting and IP/network details, registry statuses and WHOIS/RDAP events. Evidence fields are optional, and a new snapshot preserves prior captures.
3. Record each abuse database or feed sighting with its own first-seen, last-seen and optional delisting time. Credena derives the observed span from those timestamps. Mark the domain suspected, confirmed, mitigated or a false positive.
4. Record actions such as contacting a registrar, referring a report, suspending a domain or verifying mitigation. Each action records its scope, outcome, details and time alongside discovery, evidence and case changes on the threat timeline.

Feed matches record a source sighting and attempt an initial evidence snapshot. Manually opened cases also attempt a snapshot for each domain. Capture uses Google Public DNS over HTTPS and the registry and IP RDAP endpoints published by IANA. The snapshot can include DNS records, IP network registration details, registrar and public abuse email, domain statuses, and registration events. A hosting provider shown as an IP registrant identifies the network allocation and may be a CDN. Snapshots use the time of capture, and available data is saved when a lookup returns partial results. Use the domain page to add further snapshots and update sighting dates.

Use **Conversation** for internal notes and recipient replies. Create a separate share link for each recipient. The link allows access to the domain list, category, current status, shared summary and that recipient’s thread. Internal notes, other recipient threads, the timeline and evidence are private. Links expire, can be revoked and are shown in full once. Credena stores a SHA-256 hash of each bearer token. Closed cases accept internal follow-ups and display a read-only guest conversation. Configure access logging to omit tokens in `/share/` paths and verification and reset query strings.

## Statistics and Specification 11

The Statistics panel groups discoveries by day, category, source and current case status. It summarizes actions by outcome and exports the report and domain list to CSV. Case metrics use the discovery time. Actions use the action time. Completed, partial and failed monitoring runs use their finish time, and reviewed counts are domain checks across runs. Reports count suspected cases and display the current case and domain assessments.

The category list and reporting fields are informed by [ICANN’s Specification 11(3)(b) advisory](https://www.icann.org/en/contracted-parties/advisories/documents/advisory-new-gtld-registry-agreement-specification-11-3b-08-06-2017-en/). The **Spam as a delivery vector** category follows [ICANN’s description of the DNS Abuse amendments](https://www.icann.org/en/announcements/details/new-report-icanns-enforcement-of-dns-abuse-mitigation-requirements-08-11-2024-en). The worker is one part of a Specification 11 monitoring program. Operators determine their analysis schedule and retain their reports and supporting evidence.

### Coverage and methodology

Run the normal [database upgrade](#upgrade-an-existing-installation) to enable per-TLD coverage. Each new run records a breakdown by TLD, including runs over mixed inventories. Statistics, its CSV and unfiltered period PDFs show distinct inventory and successfully checked names, attempts, failures, skipped checks, unchecked names and elapsed UTC days with no successful check. Credena saves the inventory names locally once per revision so it can deduplicate names across imports. A name counts as checked when at least one configured feed successfully checks it. The same name can produce multiple attempts across feeds or runs.

A successful live lookup records the result for one domain. A successfully parsed downloaded list counts as one comparison per inventory name, including when the list has no matching sightings. Failed lookups count separately. A failed download leaves the inventory comparisons skipped. Daily gaps cover completed UTC days within the selected range. Legacy runs retain their aggregate totals, and exact coverage starts with the new runs.

| DNS abuse category | Method |
| --- | --- |
| Phishing | Spamhaus DBL phishing codes, OpenPhish, PhishTank and NetAPI phishing signals. |
| Malware | SURBL MW, Spamhaus DBL malware codes, URLhaus and NetAPI malware sinkhole signals. |
| Botnets | Spamhaus DBL botnet codes. |
| Pharming | Use a dedicated source or compare trusted DNS and delegation observations with a known-good baseline. Investigate discrepancies and record corroborated redirect or resolution abuse. |
| Spam as a delivery vector | Spamhaus DBL and SURBL ABUSE signals correlated with other DNS abuse indicators and corroborated by delivery evidence. |

Pharming relies on operator review or a dedicated feed module. For spam delivery, retain the relevant message headers or mail-gateway evidence and record the DNS abuse it delivered. URLAbuse DBL supplies unclassified leads for analyst review. Record the check sources, dates and results for any analysis performed outside the worker, including checks that found no abuse. Report each category and document source outages, gaps and follow-up checks.

## Monitoring records and evidence

Use **Cases → Threat timeline → Record action** to record when evidence became actionable, what the analyst reviewed, the decision and rationale, and the expected collateral impact. For a sponsoring registrar referral, choose the reported domain and log the evidence shared, channel and delivery reference, status, and a UTC follow-up time. Record later checks as **Registrar referral follow-up** entries linked to the original referral. The same timeline records direct registry actions and the rationale for taking no action.

The timeline and report exports retain these entries together with the analyst and action time. The **Registrar referral** entry records delivery through the operator's existing abuse channel. Mitigation and proportionality fall under Specification 6, Section 4.2, and the resulting actions are part of the statistical reports under Specification 11, Section 3(b). [ICANN DNS Abuse Advisory](https://www.icann.org/en/contracted-parties/advisories/documents/advisory-compliance-with-dns-abuse-obligations-in-the-registrar-accreditation-agreement-and-the-registry-agreement-05-02-2024-en) · [Base Registry Agreement amendment](https://itp.cdn.icann.org/en/files/registry-agreements/base-registry-agreement-global-amendment-05-04-2024-en.html)

The CLI worker loads `bootstrap/database.php` and uses the same `App\Models\CaseStore` as the panel. Feed modules return sightings and the worker handles storage.

- Each feed run has a unique `run_key`, start and finish times in Unix seconds, status, and counts of reviewed and failed domain checks. The worker records detailed coverage by TLD even when a run uses the workspace scope.
- The worker uses `CaseStore::recordMonitoring()` to group cases by feed, domain and category. The reported URL distinguishes individual sightings within a case when the feed supplies one. Repeated matches advance last seen and link to the latest positive monitoring run. Credena retains the source reference and attempts an initial evidence capture for any case domain without a snapshot.
- SURBL MW, Spamhaus DBL and URLAbuse DBL record the time a newer successful check first finds a previous listing absent. The event identifies the clearing run on the timeline. A later match renews the sighting. Failed checks leave sightings untouched, downloaded feeds leave delisting to an analyst, and case status still follows the case workflow.
- Snapshots store available DNS records, IP details, domain statuses and registration events as JSON arrays. Each snapshot has its own capture time. RDAP registration events retain their supplied action and date. Keep run records and evidence alongside the PDF and CSV reports you export for retention.

## License

Credena is licensed under the [GNU Affero General Public License, version 3.0](LICENSE) (`AGPL-3.0-only`).

Code adapted from Argora Foundry carries its [original MIT notice](licenses/foundry-mit.txt). Tabler is installed through the pinned Composer dependency. Inter’s license is included in [Inter-LICENSE.txt](public/assets/fonts/Inter-LICENSE.txt).
