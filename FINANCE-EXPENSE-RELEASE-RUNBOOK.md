# Fleet fuel expense release runbook

The Finance API v1 pilot accepts verified unpaid external fuel invoices charged to FLEET-01, category Fuel, with VENDOR_CREDIT and no Procurement purchase order. A confirmed submission creates a Finance review record only. The Finance Budget Overview and Fleet's local budget balances remain independent.

## Inline receipt release and activation

The revised Finance Option A contract sends original receipt bytes as padded standard Base64 in POST and PUT. The evidence fields are `file_name`, `sha256` and `content_base64`. The application enforces **5,242,880 bytes** before encoding, **6,990,508 characters** after encoding and **7,500,000 bytes** for the exact serialized JSON request. For phone photos aim for 1–2 MB. Fleet keeps the original bytes. Historical receipts over the limit remain available to authorized readers after integrity verification. Prepare a new compliant evidence version and have it validated again before inline submission.

Route production inline receipts through the verified encrypted MariaDB backend. Batch 14 already contains its receipt-object migration. This release introduces no migrations. Select `database` only after verifying quota, retention, encrypted backup and restore, available disk space, and the recovery time. Use the protected versioned receipt keys below and keep the six existing switches false while deploying. Preserve Finance Budget settings and credentials. Inline mode keeps signed receipt delivery disabled even if its legacy flag is set.

For a pilot of 50 inline uploads and retained revisions at the new limit, budget 262 MB of raw receipt data and reserve at least 330 MB of incremental primary database capacity. Add backup, replica, binary log, restore, and historical receipt space separately.

Capstone document handling is separate from transport. `disabled` retains the trusted scanner requirement. `synthetic` permits unscanned synthetic evidence only in local and testing environments. `organization_authorized` is reserved for an explicitly documented organizational approval in production. Finance's approval of the transport alone is insufficient. On the authorized capstone path Fleet checks size, extension, detected content, supported document structure, and integrity. It records evidence as unscanned and requires the preparer and validator to acknowledge this policy. Quarantined evidence stays quarantined. These controls do not establish malware safety. Deliver private documents as attachments with nosniff, no-store, and a sandboxed content policy.

For a later approved production cutover, configure the following in HostForge. The key map and dedicated API key are secret-manager entries. Keep the placeholder values out of effective configuration.

    FINANCE_EXPENSE_INLINE_RECEIPTS_ENABLED=true
    FINANCE_EXPENSE_CAPSTONE_DOCUMENT_POLICY=organization_authorized
    FINANCE_EXPENSE_RECEIPT_STORAGE_DRIVER=database
    FINANCE_EXPENSE_RECEIPT_KEY_VERSION=<active-version>
    FINANCE_EXPENSE_RECEIPT_KEYS=<protected JSON key map>
    FINANCE_EXPENSE_CLAMAV_SOCKET=
    FINANCE_EXPENSE_API_BASE_URL=https://hospital-fms-hospital-fms.hostforgeplatforms.com
    FINANCE_EXPENSE_OUTBOUND_API_KEY=<dedicated protected expense credential>
    FINANCE_EXPENSE_COST_CENTER_CODE=FLEET-01
    FINANCE_EXPENSE_API_TIMEOUT_SECONDS=30
    FINANCE_EXPENSE_API_CONNECT_TIMEOUT_SECONDS=5
    FINANCE_EXPENSE_INSTANCE_NAMESPACE=<registered permanent Fleet namespace>
    FINANCE_EXPENSE_PILOT_PERMISSIONS=<JSON of exact approved user grants>
    FINANCE_EXPENSE_EVIDENCE_DELIVERY_ENABLED=false
    FINANCE_EXPENSE_AUTO_SYNC_ENABLED=false

1. Confirm native PDO and the 16 MiB MariaDB packet setting, available storage, tested backups, matching key maps on all workers, and the organizational document handling approval. Require the approved Finance origin, direct validated HTTPS, a shared database or Redis cache, and isolated expense scopes. Verify effective settings without dumping configuration or secrets. Keep body and credential logging off, including reverse proxies and HTTP/APM watchers.
2. Coordinate the expense API credential and contract activation privately with Finance. Verify Finance's real body limit by using a non-mutating check or a separately authorized demo intake. The initial authorized production review uses a legitimate invoice. A synthetic demo requires a separate arrangement that cannot create real accounting records.
3. After readiness checks, set `FINANCE_EXPENSE_READINESS_VERIFIED=true` and enable only the approved preparation, write, and status capabilities as needed for the pilot. Verify signed delivery and automatic synchronization remain off. The legacy evidence hostname, trusted proxies, signed URL TTL, Cloudflare evidence-path bypass, ClamAV, persistent application volume, and a local scanner worker are unnecessary in inline capstone mode.
4. To pause, disable preparation, write, status read, evidence delivery, and readiness; leave automatic sync off. Drain in-flight attempts, preserve keys and evidence, then use separately authorized status reconciliation for ambiguous attempts. Keep Batch 13 and Batch 14 in place. Never substitute a different receipt under a frozen intent. A rejected inline receipt is blocked and its original claim stays reserved pending Finance reconciliation and an explicitly coordinated correction.

## Configuration

Keep all five feature flags and the readiness switch false on the initial deployment. The exact Fleet settings are listed below. Assign abilities to individual pilot accounts by database user ID. For example, a preparer may hold prepare and view_status. A separate validator holds validate and view_status. Grant submit and request_change explicitly to the authorized operators. A submitter must differ from the validator. Grant synchronize separately for operators who need bounded status-list refresh. Fuel record authorization still applies on every record.

| Variable | Shipped default |
| --- | --- |
| FINANCE_EXPENSE_PREPARATION_ENABLED | false |
| FINANCE_EXPENSE_WRITE_ENABLED | false |
| FINANCE_EXPENSE_STATUS_READ_ENABLED | false |
| FINANCE_EXPENSE_EVIDENCE_DELIVERY_ENABLED | false |
| FINANCE_EXPENSE_INLINE_RECEIPTS_ENABLED | false |
| FINANCE_EXPENSE_CAPSTONE_DOCUMENT_POLICY | disabled; synthetic is local/test only; organization_authorized requires documented production authorization |
| FINANCE_EXPENSE_AUTO_SYNC_ENABLED | false. This release registers no automatic schedule. |
| FINANCE_EXPENSE_READINESS_VERIFIED | false |
| FINANCE_EXPENSE_API_BASE_URL | empty; configure the exact approved HTTPS Finance origin without a path or trailing slash |
| FINANCE_EXPENSE_OUTBOUND_API_KEY | empty; configure the dedicated expense key as a protected secret once Finance issues it |
| FINANCE_EXPENSE_COST_CENTER_CODE | FLEET-01 |
| FINANCE_EXPENSE_INSTANCE_NAMESPACE | empty; register a permanent lowercase namespace of 1–32 characters using letters, digits and hyphens |
| FINANCE_EXPENSE_PILOT_PERMISSIONS | {}. Each value is an array of exact finance_expenses.* permissions. |
| FINANCE_EXPENSE_API_TIMEOUT_SECONDS | 30; range 1–30 |
| FINANCE_EXPENSE_API_CONNECT_TIMEOUT_SECONDS | 5; range 1–10, no longer than the request timeout |
| FINANCE_EXPENSE_EVIDENCE_BASE_URL | https://fleet.djnrmhs.com |
| FINANCE_EXPENSE_EVIDENCE_URL_TTL_MINUTES | 30; exact approved value |
| FINANCE_EXPENSE_EVIDENCE_TRUSTED_PROXIES | []; set JSON private ingress peer IPs or narrowly scoped CIDRs observed by PHP |
| FINANCE_EXPENSE_CLAMAV_SOCKET | empty; /run/finance-clamav/clamd.sock requests the embedded scanner and updater on a suitably sized container |
| FINANCE_EXPENSE_SCAN_TIMEOUT_SECONDS | 8; range 1–15 per ClamAV command |
| FINANCE_EXPENSE_RECEIPT_STORAGE_DRIVER | local; explicitly select database after the storage pilot checks |
| FINANCE_EXPENSE_RECEIPT_KEY_VERSION | empty; set the active version identifier for database writes |
| FINANCE_EXPENSE_RECEIPT_KEYS | {}; supply the protected JSON map of version identifiers to Base64-encoded 32-byte keys |

Finance origin is exact HTTPS on hospital-fms-hospital-fms.hostforgeplatforms.com. Allow direct port 443 egress to public IPv4 with DNS resolution, CA verification, and hostname verification. The client rejects redirects, proxies, and nonpublic DNS responses. Provide PHP 8.3 with cURL, OpenSSL, BCMath, Fileinfo, and current CA certificates. Use the same shared database or Redis cache and prefix across all workers. For database caching, verify both cache tables, including cache_locks. The expense quota is separate from Finance Budget and is limited to 60 provider requests per rolling minute, including lookups and retries.

Use the following read-only checks on each replica after deployment. Check the effective Laravel values, including any configuration cache, before testing the scanner. Keep FINANCE_EXPENSE_READINESS_VERIFIED false during infrastructure checks.

    cd /var/www/html
    curl --fail --silent --max-time 5 http://127.0.0.1/up >/dev/null
    php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); foreach (["preparation_enabled","write_enabled","status_read_enabled","evidence_delivery_enabled","auto_sync_enabled","readiness_verified"] as $key) { $enabled = config("finance_expenses.".$key); if ($enabled !== false) { fwrite(STDERR,$key." is not false\n"); exit(1); } echo $key."=false\n"; }'

## Receipt volume for the local driver

Use the repository Dockerfile and retain its entrypoint and Supervisor command. Mount a durable private volume at exactly /var/www/html/storage/app/finance-receipts. Apache serves /var/www/html/public. The public storage link, if installed, points to storage/app/public. The entrypoint sets the receipt directory itself to www-data:www-data and mode 0700 after the mount is attached. It leaves existing files and their permissions intact. Correct unsupported ownership, read-only mounts, or symlinks before use. Keep readiness disabled if initialization warns. A directory on the container overlay does not establish durability.

Every writer and serving replica must see the same private bytes. Use a verified single replica if shared durable storage is unavailable. Budget capacity based on retained receipt count and the 10 MiB local upload ceiling, plus growth and snapshots. Take a consistent encrypted database backup and matching volume snapshot, keep the associated application key in the secret manager, and test restoration and SHA-256 verification together. If HostForge cannot provide the required mount, keep preparation and delivery off and follow the database storage preflight below.

    cd /var/www/html
    receipt_root=/var/www/html/storage/app/finance-receipts
    stat -c '%U:%G %a %n' "$receipt_root"
    test ! -L "$receipt_root"
    awk -v path="$receipt_root" '$5 == path { print "Receipt volume mounted"; found=1 } END { exit !found }' /proc/self/mountinfo
    su -s /bin/sh www-data -c 'test -r /var/www/html/storage/app/finance-receipts && test -w /var/www/html/storage/app/finance-receipts && test -x /var/www/html/storage/app/finance-receipts'

Use an approved nonfinancial marker for the durability check. As www-data, create it with mktemp /var/www/html/storage/app/finance-receipts/.fleet-volume-check.XXXXXX, write a nonsecret string, and record its path and sha256sum. Compare the exact hash on every replica after an approved restart and redeployment, then remove only that marker. Keep it out of the application receipt workflow.

## Database receipt storage

The production directory currently resolves to the container overlay. Leave all five capability flags and readiness false during release, with `FINANCE_EXPENSE_CLAMAV_SOCKET=` empty. Inline capstone handling follows the explicit authorization above. Strict scanner and signed receipt workflows still require a trusted scanner. The directory existing, or the database being reachable, does not establish readiness.

1. Confirm the HostForge database quota, growth alerts, encrypted backups, binary log and replica headroom, retention approval, and restore time. Keep `local` selected while releasing the code and additive `create_finance_expense_receipt_objects_table` migration. Previously applied migrations stay in place. Keep expense gates off. Once the new table contains evidence, leave it in place during application rollback and disable the capabilities. The migration rejects dropping a nonempty table.
2. Set the same `database` driver, active key-version identifier and protected key map on every Fleet worker only during the approved storage cutover. Use distinct random 32-byte receipt keys independent of APP_KEY and Finance API keys. A key ID must start with a lowercase letter and contain at most 32 lowercase letters, digits, underscores or hyphens. To generate a key, use the organization secret manager's secure random generator and Base64-encode the 32 bytes. Keep the key map out of logs and SQL backups. Protect any Laravel configuration cache containing it, and maintain a separate recoverable copy in the approved secret manager. Refresh effective configuration on every worker. Give the routine application role only the database permissions needed for Fleet and use a separate authorized account for schema changes where supported.
3. Rotate by adding a new version to the map on all workers before changing the active version. Old chunks remain encrypted with their original key. Retain those keys for every object and backup in scope. Losing a key makes its receipts unreadable, even from a complete database backup. If a key leaks, involve the security and records owners before planning any re-encryption or retirement.
4. Before switching a deployment with existing local receipts, disable all expense capabilities and inventory every receipt path, referencing version, original byte length and SHA-256. Take consistent backups of the database and local private files. Have a separately approved maintenance migration verify every original and write each unique object once, then update only its storage locator on all referencing versions in that same transaction. Preserve UUID filenames, evidence IDs, scan history, contents and checksums. Verify every historical download and affected signed-link operation before activating the database driver. No transfer runs automatically. The driver switch alone leaves existing local evidence on disk and makes it unavailable through the database driver. Retain original files and rollback backups under the approved retention policy.

The table stores 1 MiB ciphertext chunks in `LONGBLOB` columns on MariaDB and MySQL. Each chunk adds 28 bytes for the nonce and authentication tag. The associated evidence version holds plaintext size, MIME type and SHA-256. A maximum 10,000,000-byte receipt uses 10 rows and 280 cryptographic overhead bytes before page and index overhead. Changes to evidence metadata can reuse the same object. A replacement file uses new space and the earlier evidence is retained. For a conservative pilot, budget up to 50 maximum-size retained uploads including revisions, about 500 MB of ciphertext. Reserve at least 625 MB of incremental database capacity for primary receipt data and measure the actual overhead. At 100 retained uploads per month including revisions, the upper bound is about 12 GB per year of raw receipt data. Reserve at least 15 GB for primary data at that rate, plus storage for backup copies, binary logs, replicas and temporary restore space. Actual quotas, traffic and storage allocations still need owner verification.

Set a pilot upload and revision count based on that confirmed capacity, monitor database usage and replication lag daily during the pilot, and pause preparation before capacity is exhausted. A failed write rolls back the evidence transaction. Existing records stay private and are retained. Database storage uses the 10,000,000-byte cap and never falls back to the local disk.

Take regular consistent encrypted backups that cover receipt chunks and their evidence, with a retention schedule and backup frequency based on approved loss and recovery targets. For a MariaDB logical backup use `mariadb-dump --single-transaction --hex-blob --skip-extended-insert --max-allowed-packet=16777216`. Use a restore client with `--max-allowed-packet=16777216` and a disposable target for a restore drill. Hex dump output uses about 20 MB before compression for a maximum-size receipt, split into separate SQL rows of about 2.1 MB each. Plan binary log, replica and backup space separately, and measure the restore time and verify exact decrypted size and SHA-256 with the key from the protected backup. Never publish a dump or raw receipt.

If database capacity, backup or retention requirements rule out MariaDB, a private object store requires separate approval and a Fleet adapter. Require an approved processing region, public access blocking, least-privilege credentials, encryption, versioning, backups and tested restores. Preserve immutable object keys, size and SHA-256 verification, quarantine, and Fleet-signed delivery. Verify the same bytes across replicas and after restore before allowing preparation or delivery.

### Generate and protect receipt keys

For this release keep the driver `local`, the key version blank, the key map `{}`, the ClamAV socket blank, and the scan timeout at `8`. Generate a key only for the separately approved database cutover. On an approved encrypted workstation, use a private local directory outside the repository and an approved secret manager that can import a file.

    set -eu
    umask 077
    key_dir=$(mktemp -d "${TMPDIR:-/tmp}/fleet-receipt-key.XXXXXX")
    key_file="$key_dir/receipt-keys.json"
    php -n -r '$json = json_encode(["v1" => base64_encode(random_bytes(32))], JSON_THROW_ON_ERROR); if (file_put_contents($argv[1], $json) !== strlen($json)) { exit(1); }' "$key_file"
    printf 'Import the private JSON key map from %s\n' "$key_file"

Import the file directly as the protected `FINANCE_EXPENSE_RECEIPT_KEYS` value. The format is a JSON object such as `{"v1":"<Base64 of exactly 32 random bytes>"}`. Keep the map out of stdout, chat, Git, and migration or configuration logs. Remove the temporary local file after secure import and backup. Set `FINANCE_EXPENSE_RECEIPT_KEY_VERSION=v1` and `FINANCE_EXPENSE_RECEIPT_STORAGE_DRIVER=database` only at the approved cutover. Retain both the receipt key map and the existing APP_KEY in the secret manager, separately from the database backups. Restore using the matching historical versions on an isolated target before enabling any expense capability.

## Current HostForge limit and external scanner

This section describes a future trusted-scanner deployment. The inline capstone policy does not require a scanner service.

The current production Fleet container is limited to 1 GiB and one vCPU. Keep `FINANCE_EXPENSE_CLAMAV_SOCKET=` and the five expense capability flags and readiness switch false on every replica. Keep Finance Budget settings as configured. Use `supervisorctl -c /etc/supervisor/conf.d/fleet.conf status` to confirm Apache and the scheduler are `RUNNING` and both Finance scanner programs are `EXITED`. No external scanner settings are available in this release.

1. Have the infrastructure and privacy owners approve a separate scanner host and data region. Start with 4 GiB RAM and two vCPUs, and reserve at least 5 GiB of free disk for ClamAV signatures and updates. Move to 8 GiB if signature validation, reload or concurrent scans leave insufficient headroom. Measure peak memory and latency with synthetic maximum-size documents through an update and reload. Keep these resources independent of Fleet's HostForge allocation. [ClamAV requirements](https://docs.clamav.net/#recommended-system-requirements)
2. On the separate host, run ClamAV through a private Unix socket with a single signed-signature updater and a TLS gateway that accepts only authenticated Fleet requests. Approve the exact HTTPS origin and the dedicated credential or client certificate, and require CA and hostname validation, destination allowlisting, no redirects, and bounded connection, scan and response sizes. Permit Fleet egress only to the approved destination. A managed scanner is an alternative once privacy, processing region, retention, authentication and a compatible result contract are approved. Keep raw `clamd` TCP private and hospital documents off public malware analysis services. [ClamAV socket and protocol documentation](https://docs.clamav.net/manual/Usage/Scanning.html)
3. Provide the Fleet maintainer with the approved origin and scanner API contract. Transfer the dedicated credential separately through the secret manager. The adapter must stream at most 10,000,000 bytes, verify that an explicit clean verdict and signature freshness refer to the exact immutable receipt SHA-256, and quarantine failures. Require outage, timeout, malformed response, stale signatures, checksum mismatch, infected, size, authentication, redirect and TLS tests with synthetic files. Block logging or retaining receipt bodies and credentials. Keep expense readiness false until the real service and durable private storage both pass the owner checks.

An on-demand `clamscan` process still loads the signature database for each invocation. A standalone, offline ClamAV 1.4.7 scan of synthetic clean and EICAR fixtures peaked at 1,122,783,232 bytes before adding any Fleet workload. The bundled signature snapshot was older than Fleet's acceptance window and was used only to measure memory. As a compute budget example, AWS lists Linux bundles with two vCPUs at US$24/month for 4 GB and US$44/month for 8 GB. Confirm rates, region, storage, backups and operations after an approved host is chosen. [ClamAV scanning tools](https://docs.clamav.net/manual/Usage/Scanning.html), [AWS Lightsail list pricing](https://aws.amazon.com/lightsail/pricing/)

## Embedded ClamAV

Use this section only for a separately sized Fleet environment. The image retains Debian clamav-daemon, clamav-freshclam, and clamdscan for the local Unix-socket workflow. These packages use image space, with no background scanner memory or CPU use while the processes are off. To start either daemon, set `FINANCE_EXPENSE_CLAMAV_SOCKET=/run/finance-clamav/clamd.sock` and use a private cgroup namespace that reports an explicit container memory limit of at least 3 GiB. An uncapped or ambiguous cgroup keeps the daemons off. Confirm the host and any enclosing cgroups also have enough memory, and use the combined workload sizing below. The socket is clamav:clamav mode 0660 inside a mode 0750 directory. Apache's www-data account belongs to the clamav group. Keep the connection Unix-only.

The scanner waits up to 15 minutes for the official main, daily, and bytecode databases. Apache and the Laravel scheduler start independently. Failed scanner processes stay stopped. FreshClam makes six update checks daily, allows five minutes per signature download attempt, verifies new databases, and requires DNS and HTTPS to the official ClamAV CDN. clamd checks the databases every five minutes and reloads without overlapping engines. Use a single updater per signature directory. An optional persistent signature cache at /var/lib/clamav must use a single writer and clamav ownership. Otherwise each replica uses its own cache.

The application uses NUL-framed VERSION and INSTREAM and accepts an exact clean result for the submitted bytes. It refuses signatures older than 72 hours and quarantines any non-clean result or scanner failure. The default eight-second deadline applies separately to each command. The daemon allows two scanner threads, a queue of eight, a 10 MiB stream and per-file limit, and a 50 MiB aggregate scan limit. It flags encrypted files and supported scan-limit exceedances.

ClamAV recommends 3–4 GiB RAM for container scanning, one 2 GHz or faster CPU, and 5 GiB of free disk for ClamAV itself. Budget additional headroom for Fleet and FreshClam database validation. Start capacity testing at 6 GiB RAM and two vCPUs per enabled replica and measure startup, scan, reload and update peaks. This is a planning recommendation. HostForge capacity is unverified. Size the private receipt volume separately. [ClamAV resource requirements](https://docs.clamav.net/#recommended-system-requirements)

    supervisorctl -c /etc/supervisor/conf.d/fleet.conf status
    stat -c '%U:%G %a %n' /run/finance-clamav /run/finance-clamav/clamd.sock
    su -s /bin/sh www-data -c 'id; clamdscan --config-file=/etc/clamav/finance-clamd.conf --ping=1; clamdscan --config-file=/etc/clamav/finance-clamd.conf --version'

If signatures arrive after the startup deadline, start the stopped scanner with supervisorctl -c /etc/supervisor/conf.d/fleet.conf start finance-clamd. If the updater failed, fix the cause and use the corresponding start finance-freshclam command only when no updater is running. Keep readiness and all expense flags off during the checks.

Use two approved temporary fixtures outside the receipt directory, one harmless clean file and the official harmless EICAR antivirus test file. From the container shell, substitute their exact paths and run the following commands. Require exit zero for the clean file and exit one with FOUND for EICAR. A connection error is not a successful detection. Run the application's scanner adapter against the same fixtures and verify that it accepts the clean bytes and rejects the EICAR bytes. Remove the temporary fixtures when done. [Official harmless EICAR test file](https://www.eicar.org/download-anti-malware-testfile/)

    su -s /bin/sh www-data -c 'clamdscan --stream --config-file=/etc/clamav/finance-clamd.conf /tmp/fleet-clean.txt'
    su -s /bin/sh www-data -c 'clamdscan --stream --config-file=/etc/clamav/finance-clamd.conf /tmp/fleet-eicar.com.txt'
    cd /var/www/html
    su -s /bin/sh www-data -c 'php' <<'PHP'
    <?php
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $scanner = $app->make(App\Services\ClamAvFinanceExpenseScanner::class);
    $clean = file_get_contents('/tmp/fleet-clean.txt');
    $eicar = file_get_contents('/tmp/fleet-eicar.com.txt');
    if (!is_string($clean) || !is_string($eicar) || !$scanner->ready()
        || !$scanner->isClean($clean, 'text/plain') || $scanner->isClean($eicar, 'text/plain')) {
        exit(1);
    }
    echo "Scanner adapter checks passed\n";
    PHP

## Upload configuration and Apache verification

The image installs docker/finance-uploads.ini into /usr/local/etc/php/conf.d/ for CLI and Apache PHP. Expect upload_max_filesize=10M and post_max_size=12M. The extra 2 MiB allows for multipart overhead. Keep Apache, HostForge and Cloudflare request-body limits at or above 12 MiB for receipt uploads. Verify memory, input time, execution time and gateway timeout headroom at realistic concurrency. Application uploads remain capped at 10 MiB and the provider-facing receipt remains capped at 10,000,000 bytes.

    apache2ctl -t
    apache2ctl -M | grep php_module
    php --ini
    php -r 'foreach (["upload_max_filesize","post_max_size","memory_limit","max_input_time","max_execution_time"] as $key) echo "$key=", ini_get($key), PHP_EOL;'

Use this root-console probe to verify Apache PHP without publishing diagnostics. It uses the installed Apache PHP module on container loopback and leaves the running Fleet listener and public document root alone.

    (
        set -eu
        probe=$(mktemp -d /tmp/fleet-upload-probe.XXXXXX)
        apache_pid=
        trap 'if [ -n "$apache_pid" ]; then kill "$apache_pid" 2>/dev/null || true; wait "$apache_pid" 2>/dev/null || true; fi; rm -f "$probe/httpd.conf" "$probe/httpd.pid" "$probe/error.log" "$probe/limits.php"; rmdir "$probe"' EXIT
        chmod 0755 "$probe"
        cat > "$probe/httpd.conf" <<EOF
    ServerRoot "/etc/apache2"
    ServerName localhost
    Listen 127.0.0.1:18081
    PidFile "$probe/httpd.pid"
    ErrorLog "$probe/error.log"
    IncludeOptional /etc/apache2/mods-enabled/*.load
    TypesConfig /etc/mime.types
    User www-data
    Group www-data
    DocumentRoot "$probe"
    <Directory "$probe">
        AllowOverride None
        Require local
        <Files "limits.php">
            SetHandler application/x-httpd-php
        </Files>
    </Directory>
    EOF
        cat > "$probe/limits.php" <<'PHP'
    <?php
    header('Content-Type: text/plain');
    if (PHP_SAPI !== 'apache2handler' || ini_get('upload_max_filesize') !== '10M' || ini_get('post_max_size') !== '12M') {
        http_response_code(500);
    }
    echo PHP_SAPI, "\n";
    foreach (['upload_max_filesize','post_max_size','memory_limit','max_input_time','max_execution_time'] as $key) {
        echo $key, '=', ini_get($key), "\n";
    }
    PHP
        chmod 0644 "$probe/limits.php"
        apache2 -t -f "$probe/httpd.conf"
        setsid apache2 -f "$probe/httpd.conf" -DFOREGROUND &
        apache_pid=$!
        for attempt in 1 2 3 4 5; do
            if curl --fail --silent --max-time 3 http://127.0.0.1:18081/limits.php; then exit 0; fi
            sleep 1
        done
        cat "$probe/error.log" >&2
        exit 1
    )

Review HostForge-specific overrides to the live Apache command, vhost directives and PHP scan directory before relying on this result. If the platform uses another PHP SAPI or injects overrides, verify the actual runtime using an equivalent loopback-only probe.

## Evidence host and caching

These checks apply only to the optional legacy signed-receipt contract. Keep evidence delivery off for inline transport.

Configure APP_URL as https://fleet.djnrmhs.com and APP_DEBUG=false. At the last trusted ingress, preserve the approved Host, overwrite any client-supplied forwarded host and scheme, and restrict direct origin access. Supply only the observed trusted ingress peer addresses. Every worker must share the same APP_KEY and use synchronized clocks. Preserve the signed request target and query string at the origin; do not reorder or rewrite its parameters. Keep the evidence path outside login redirects and browser challenges that prevent Finance from downloading. Use a narrow exception if the edge currently imposes those challenges.

In Cloudflare Cache Rules, set **Cache eligibility → Bypass cache** for this expression. Position it so no later cache rule overrides the bypass.

    (http.host eq "fleet.djnrmhs.com" and (
      http.request.uri.path eq "/api/v1/integrations/finance/evidence" or
      starts_with(http.request.uri.path, "/api/v1/integrations/finance/evidence/")
    ))

The expression matches every query-string variant. No Worker, Cache Everything rule, transform, or intermediary should cache evidence success or error responses. Verify Cache-Control contains private and no-store. Verify requests through the actual edge do not become cache hits, including malformed and expired links. Do not distribute valid signed URLs while testing.

Exclude this route from full-URL logs and traces in Cloudflare, the HostForge proxy, Apache, APM and analytics. In the active Apache virtual host, use a path-only format such as %m %U %>s for this route or omit it using a SetEnvIf Request_URI condition and CustomLog env=!finance_evidence. Ensure every combined access sink skips it. Do not record %r, %q, or the Referer. Verify the actual Apache virtual host and the upstream proxy with a dummy query marker, including an error response, before enabling delivery. Redact bodies and auth headers in outbound Finance telemetry. The application keeps signed receipt URLs out of expense records and browser responses and returns private/no-store headers itself.

For the default Apache virtual host, replace its unconditional combined access log with the two conditional log entries below as part of an approved configuration release. Apply equivalent masking at HostForge and Cloudflare. Check that no other access sink or error-page trace records the marker.

    SetEnvIf Request_URI "^/api/v1/integrations/finance/evidence(/|$)" finance_evidence
    CustomLog ${APACHE_LOG_DIR}/access.log combined env=!finance_evidence
    CustomLog ${APACHE_LOG_DIR}/access.log "%m %U %>s" env=finance_evidence

With evidence delivery off, the owner can check the edge using an unsigned request and a nonsecret marker. Expect a 404 with Cache-Control containing private and no-store, no edge cache hit on a repeated request, and no query marker in access or tracing logs. During later authorized receipt delivery verification, confirm that an expired or tampered signature also produces a noncacheable error.

    curl --silent --show-error --max-time 10 -D - -o /dev/null 'https://fleet.djnrmhs.com/api/v1/integrations/finance/evidence/00000000-0000-0000-0000-000000000000?audit=phase10h-log-probe'

Reference documentation: [Cloudflare cache bypass](https://developers.cloudflare.com/cache/how-to/cache-rules/settings/) and [ClamD protocol](https://docs.clamav.net/manual/Usage/ClamdProtocol.html).

## Migration, backups, and rollback

1. Keep all five expense capabilities and the readiness switch off and the driver set to `local`. Verify the running release and application health. Before migrating, have the authorized database operator take a consistent encrypted database backup and verify it can be restored to an isolated target. If existing local receipts are present, include a matching immutable backup of the private files and verify their SHA-256 after restore. Keep the existing APP_KEY and any receipt key versions needed for recovery in the secret manager.
2. From one authorized production application container running the reviewed release, verify the three Finance Expense migrations and the Clinic1 dispatch lifecycle migration recorded in Batch 13, and the receipt object migration recorded in Batch 14. This release applies no migrations.

       cd /var/www/html
       php artisan migrate:status --no-interaction

   If rollback is needed after evidence exists, disable the expense capabilities and retain the receipt table and its keys. The receipt migration refuses to drop a nonempty table.

3. Refresh Laravel configuration on every replica under the injected runtime environment and verify effective flags without displaying secrets. Verify storage and authorization, with the scanner and edge checks only for the legacy signed transport. Prepare only a legitimate invoice with the Finance team.
4. During the separately authorized activation, obtain the dedicated key, confirm Finance has enabled its expense endpoints, verify connectivity within the approved scope, then enable only the necessary capabilities for the first authorized invoice. Verify SUBMITTED and the receipt copy with Finance. Confirm there was no immediate AP bill, journal, commitment, voucher, or payment.
5. To stop activity, turn off preparation, status read, writes and evidence delivery as appropriate. Refresh effective configuration on every replica and drain in-flight requests. Reconcile any ambiguous operation with Finance using its permanent ID and original revision. Preserve receipts, operation records and claims. After provider activity, prefer a forward fix or code rollback with feature flags off and the schema retained. The workflow migration refuses rollback after v1 validation snapshots, intents, observations or checkpoints exist.

## Fleet retry and synchronization behavior

One confirmation freezes the actor, validation timestamp, amount, revision and evidence checksum. Inline dispatch reconstructs Base64 from the immutable encrypted receipt. The semantic digest excludes Base64 and legacy signed URLs. Finance's fingerprint is retained as provider metadata. A request gets one initial write and at most one reconciled resend. Reconciliation permits up to four detail lookups and respects in-progress delays and the shared rate limit. An authoritative authenticated NOT_FOUND can authorize resending an ambiguous initial submission. A correction or cancellation requires a valid detail response proving its action has not yet been applied. Inline EVIDENCE_INVALID and EVIDENCE_CHECKSUM_MISMATCH block resends, retain claims and original evidence, and permit read-only status reconciliation. EVIDENCE_UNAVAILABLE and signed URL renewal apply only to the legacy signed transport. Idempotency and duplicate-receipt conflicts go to Finance for manual review.

Manual status synchronization processes up to three list pages in a 90-second run, with page size 50. It durably records cursor and inclusive anchor, checks repeated cursors and uses the detail endpoint for abbreviated observations. The watermark progresses only from processed list timestamps, so an abbreviated list may replay the same boundary. Matching observations are deduplicated by provider sequence. Fleet stores only recognized local expenses available to the authorized operator.

Fleet holds unexplained differences between the operational refuel date and receipt date. It sends the verified receipt date and keeps both dates locally. Decimal tolerance is inclusive at PHP 0.05 using unrounded product arithmetic. Finance hard-blocks its documented duplicate receipt claims and matching AP bills, while petty cash matches are reviewer warnings. Fleet's local receipt matching covers Fleet data available to it and does not attest to external coverage.

## Pilot handoff and retirement of the internal Finance role

Authorized Dispatchers prepare expense evidence and manually
submit independently validated expenses. Fleet Managers
perform operational evidence validation. The external
Financial Management System owns financial review, budget
administration, vouchers and payment.

Fleet Manager, Maintenance and IT Admin retain authorized
read access to Finance Budget Overview. Historical Fleet
budgets and traffic settlement records remain preserved.

Local budget-management write permissions remain retired.
Fleet Managers may record externally verified traffic
settlement information. Paid and partially paid statuses
require a payment date and supporting payment reference.
Financial approval and payment processing remain outside Fleet.

### Before an authorized rollout

1. An IT Admin opens **System → User Management** and verifies that account 1 is the active Fleet Manager, account 5 is the legacy Finance account, and the assigned operator is an active Dispatcher. The authorized account detail endpoint is `GET /settings/accounts/{user}`. Confirm only the ID, role and status needed for the handoff. The Dispatcher ID must come from the account directory and the operational owner.
2. With approved read-only database access, inventory every row with `users.role = 'finance'` and confirm applicable account IDs and status. Count the references before retirement. The verified pre-retirement inventory for legacy account ID 5 contains eight historical audit references and five authentication code references. Check `audit_logs.user_id` and account-target audit records, `authentication_codes.user_id`, `finance_expense_evidence_versions.prepared_by`, `finance_expense_requests.validated_by` and `submitted_by`, and `finance_expense_operations.actor_id` and `finance_expense_events.actor_id`. Review declared user references through MariaDB `information_schema.KEY_COLUMN_USAGE` scoped to the Fleet schema, plus application-managed user references without foreign keys. Keep the audit, authentication code and evidence identities as originally recorded.
3. Keep `FINANCE_EXPENSE_WRITE_ENABLED=false` and `FINANCE_EXPENSE_AUTO_SYNC_ENABLED=false`. During the authorized rollout, replace the existing `FINANCE_EXPENSE_PILOT_PERMISSIONS` with the verified configuration below. User ID 1 is the Fleet Manager validator. User ID 7 is the authorized Dispatcher preparer and submitter. Remove all pilot grants from retired Finance account ID 5. Verify effective permissions in every application worker without displaying credentials.

```json
{
  "1": [
    "finance_expenses.validate",
    "finance_expenses.view_status"
  ],
  "7": [
    "finance_expenses.prepare",
    "finance_expenses.submit",
    "finance_expenses.view_status",
    "finance_expenses.request_change"
  ]
}
```

Dispatcher ID 7 is authorized to request expense corrections and cancellations, subject to existing workflow safeguards. No synchronization grant is required. Fuel Log authorization and feature switches continue to apply to every action.

4. After authorized deployment, the IT Admin uses **Deactivate** in User Management for each confirmed legacy account. This sets the status to inactive and records an account audit event. The role string and user ID stay in place. Verify denied login and revoked access from an existing session, and compare the historical references with the pre-retirement inventory. No database migration, direct database update, deletion, or role reassignment is needed. If the application release is rolled back, keep the retired accounts inactive, leave their pilot grants removed and keep expense writes and automatic synchronization off. Any account reactivation requires separate access approval.

### Existing synthetic draft FUEL-2026-12001

1. Open the existing Fuel Log and confirm vehicle P-01, 10 liters, PHP 560.00, Company Account and `CAPSTONE TEST ONLY`. Confirm that the existing Finance expense is editable and has no accepted revision, provider reference, or submission operations. If the current attempt is frozen or its remote result is uncertain, stop for a separately authorized reconciliation.
2. Have the named Dispatcher open the existing evidence editor and save a new evidence version while retaining the existing encrypted receipt. Confirm the permanent transaction ID `FLEET-DJNRMHS-FLEET-FUEL-000001`, the same vendor/document identity and claim, and the original evidence version 1 prepared by Fleet Manager ID 1. Preserve the original evidence, receipt checksum, transaction identity and historical attribution. Keep the amount and source Fuel Log unchanged. Use genuine procurement screening evidence if screening needs renewal. Reusing the same reference preserves the old screening timestamp.
3. Have account 1 independently review and validate the Dispatcher's new evidence version. The Dispatcher must create the new evidence version before Fleet Manager validation. Confirm the validator snapshot refers to that version and the original preparation history remains intact. Stop at validated evidence while writes are disabled. Any later approved manual submission must come from the Dispatcher, who is distinct from the validator. Financial approval remains in the external system.
