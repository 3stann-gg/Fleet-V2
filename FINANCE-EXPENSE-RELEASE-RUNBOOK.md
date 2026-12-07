# Fleet fuel expense release runbook

The Finance API v1 pilot accepts verified unpaid external fuel invoices charged to FLEET-01, category Fuel, with VENDOR_CREDIT and no Procurement purchase order. A confirmed submission creates a Finance review record only. The Finance Budget Overview and Fleet's local budget balances remain independent.

## Configuration

Keep all five feature flags and the readiness switch false on the initial deployment. The exact Fleet settings are listed below. Assign abilities to individual pilot accounts by database user ID. For example, a preparer may hold prepare and view_status. A separate validator holds validate and view_status. Grant submit and request_change explicitly to the authorized operators. A submitter must differ from the validator. Grant synchronize separately for operators who need bounded status-list refresh. Fuel record authorization still applies on every record.

| Variable | Shipped default |
| --- | --- |
| FINANCE_EXPENSE_PREPARATION_ENABLED | false |
| FINANCE_EXPENSE_WRITE_ENABLED | false |
| FINANCE_EXPENSE_STATUS_READ_ENABLED | false |
| FINANCE_EXPENSE_EVIDENCE_DELIVERY_ENABLED | false |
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
| FINANCE_EXPENSE_CLAMAV_SOCKET | empty; /run/finance-clamav/clamd.sock starts the embedded scanner and updater |
| FINANCE_EXPENSE_SCAN_TIMEOUT_SECONDS | 8; range 1–15 per ClamAV command |

Finance origin is exact HTTPS on hospital-fms-hospital-fms.hostforgeplatforms.com. Allow direct port 443 egress to public IPv4 with DNS resolution, CA verification, and hostname verification. The client rejects redirects, proxies, and nonpublic DNS responses. Provide PHP 8.3 with cURL, OpenSSL, BCMath, Fileinfo, and current CA certificates. Use the same shared database or Redis cache and prefix across all workers. For database caching, verify both cache tables, including cache_locks. The expense quota is separate from Finance Budget and is limited to 60 provider requests per rolling minute, including lookups and retries.

Use the following read-only checks on each replica after deployment. Check the effective Laravel values, including any configuration cache, before testing the scanner. Keep FINANCE_EXPENSE_READINESS_VERIFIED false during infrastructure checks. The socket setting alone only runs the two ClamAV processes.

    cd /var/www/html
    curl --fail --silent --max-time 5 http://127.0.0.1/up >/dev/null
    php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); foreach (["preparation_enabled","write_enabled","status_read_enabled","evidence_delivery_enabled","auto_sync_enabled","readiness_verified"] as $key) { $enabled = config("finance_expenses.".$key); if ($enabled !== false) { fwrite(STDERR,$key." is not false\n"); exit(1); } echo $key."=false\n"; }'

## HostForge receipt volume

Use the repository Dockerfile and retain its entrypoint and Supervisor command. Mount a durable private volume at exactly /var/www/html/storage/app/finance-receipts. Apache serves /var/www/html/public. The public storage link, if installed, points to storage/app/public. The entrypoint sets the receipt directory itself to www-data:www-data and mode 0700 after the mount is attached. It leaves existing files and their permissions intact. Correct unsupported ownership, read-only mounts, or symlinks before use. Keep readiness disabled if initialization warns. A directory on the container overlay does not establish durability.

Every writer and serving replica must see the same private bytes. Use a verified single replica if shared durable storage is unavailable. Budget capacity based on retained receipt count and the 10 MiB local upload ceiling, plus growth and snapshots. Take a consistent encrypted database backup and matching volume snapshot, keep the associated application key in the secret manager, and test restoration and SHA-256 verification together. If HostForge cannot provide the required mount, keep preparation and delivery off and obtain approval for a durable private-storage alternative. The application continues to use its local-disk backend.

    cd /var/www/html
    receipt_root=/var/www/html/storage/app/finance-receipts
    stat -c '%U:%G %a %n' "$receipt_root"
    test ! -L "$receipt_root"
    awk -v path="$receipt_root" '$5 == path { print "Receipt volume mounted"; found=1 } END { exit !found }' /proc/self/mountinfo
    su -s /bin/sh www-data -c 'test -r /var/www/html/storage/app/finance-receipts && test -w /var/www/html/storage/app/finance-receipts && test -x /var/www/html/storage/app/finance-receipts'

Use an approved nonfinancial marker for the durability check. As www-data, create it with mktemp /var/www/html/storage/app/finance-receipts/.fleet-volume-check.XXXXXX, write a nonsecret string, and record its path and sha256sum. Compare the exact hash on every replica after an approved restart and redeployment, then remove only that marker. Keep it out of the application receipt workflow.

## Embedded ClamAV

The image installs Debian clamav-daemon, clamav-freshclam, and clamdscan. Supervisor starts one clamd and one FreshClam process as clamav when FINANCE_EXPENSE_CLAMAV_SOCKET=/run/finance-clamav/clamd.sock. With the socket setting empty, both exit by design. The socket is clamav:clamav mode 0660 inside a mode 0750 directory. Apache's www-data account belongs to the clamav group. Keep the connection Unix-only. A separate scanner is compatible only if HostForge can securely share a Unix socket with Fleet and support these access, resource, and update controls. This release assumes no such HostForge provision.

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

1. Keep expense features disabled. Verify the deployed commit, all existing migration status, and health. Take a consistent encrypted database backup and an immutable snapshot of the private receipt volume. Keep the corresponding APP_KEY available to the restore process through the secret manager. Test restore with both backups and verify stored SHA-256 checksums.
2. The owner confirmed that the three Finance expense migrations and the Clinic1 dispatch lifecycle migration are already applied in Batch 13. Use php artisan migrate:status --no-interaction to verify. This infrastructure release has no migrations to execute. Do not repeat or roll back the completed migrations.
3. Refresh Laravel configuration on every replica under the injected runtime environment and verify effective flags without displaying secrets. Verify scanner, storage, edge controls and authorization. Prepare only a legitimate invoice with the Finance team. Do not use synthetic records in production.
4. During the separately authorized activation, obtain the dedicated key, confirm Finance has enabled its expense endpoints, verify connectivity within the approved scope, then enable only the necessary capabilities for the first authorized invoice. Verify SUBMITTED and the receipt copy with Finance. Confirm there was no immediate AP bill, journal, commitment, voucher, or payment.
5. To stop activity, turn off preparation, status read, writes and evidence delivery as appropriate. Refresh effective configuration on every replica and drain in-flight requests. Reconcile any ambiguous operation with Finance using its permanent ID and original revision. Preserve receipts, operation records and claims. After provider activity, prefer a forward fix or code rollback with feature flags off and the schema retained. The workflow migration refuses rollback after v1 validation snapshots, intents, observations or checkpoints exist.

## Fleet retry and synchronization behavior

One confirmation freezes the actor, validation timestamp, amount, revision and evidence checksum. Signed URLs are regenerated per eligible attempt and excluded from the semantic digest. Finance's fingerprint is retained as provider metadata. A request gets one initial write and at most one reconciled resend. Reconciliation permits up to four detail lookups and respects in-progress delays and the shared rate limit. A documented authenticated NOT_FOUND can authorize resending an initial submission. A correction or cancellation requires a valid detail response proving its action has not yet been applied. A checksum mismatch keeps the evidence and original identity. An authorized operator may confirm the delivery problem was investigated and corrected before the single reconciled resend. Idempotency and duplicate-receipt conflicts go to Finance for manual review.

Manual status synchronization processes up to three list pages in a 90-second run, with page size 50. It durably records cursor and inclusive anchor, checks repeated cursors and uses the detail endpoint for abbreviated observations. The watermark progresses only from processed list timestamps, so an abbreviated list may replay the same boundary. Matching observations are deduplicated by provider sequence. Fleet stores only recognized local expenses available to the authorized operator.

Fleet holds unexplained differences between the operational refuel date and receipt date. It sends the verified receipt date and keeps both dates locally. Decimal tolerance is inclusive at PHP 0.05 using unrounded product arithmetic. Finance hard-blocks its documented duplicate receipt claims and matching AP bills, while petty cash matches are reviewer warnings. Fleet's local receipt matching covers Fleet data available to it and does not attest to external coverage.
