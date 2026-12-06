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
| FINANCE_EXPENSE_CLAMAV_SOCKET | empty; set the provisioned absolute Unix socket path ending in .sock |
| FINANCE_EXPENSE_SCAN_TIMEOUT_SECONDS | 8; range 1–15 per ClamAV command |

Finance origin is exact HTTPS on hospital-fms-hospital-fms.hostforgeplatforms.com. Allow direct port 443 egress to public IPv4 with DNS resolution, CA verification, and hostname verification. The client rejects redirects, proxies, and nonpublic DNS responses. Provide PHP 8.3 with cURL, OpenSSL, BCMath, Fileinfo, and current CA certificates. Use the same shared database or Redis cache and prefix across all workers. For database caching, verify both cache tables, including cache_locks. The expense quota is separate from Finance Budget and is limited to 60 provider requests per rolling minute, including lookups and retries.

## Receipt storage and scanning

Mount persistent private storage at /var/www/html/storage/app/finance-receipts. Apache serves /var/www/html/public and the public storage symlink targets storage/app/public. Keep the receipt path outside both. Use private receipt file permissions, restrict the directory to the runtime user and backup service, and make it readable and writable to PHP running as www-data. Every serving replica must see the same immutable bytes. A separate ephemeral volume on each replica is insufficient. Verify the bytes and checksum while serving from different workers and after an approved redeploy.

Provide a supported ClamAV clamd daemon beside the workload or in a sidecar sharing a private Unix socket with PHP. Configure LocalSocket, restricted socket permissions (such as mode 0660 with a shared service group), and signature updates through FreshClam or equivalent managed updates. Do not expose the scanner over public TCP. Verify the database age, real clean fixture and standard harmless antivirus test file, and behavior when the scanner disconnects. The application requires a database timestamp no older than 72 hours and recognizes only the exact clean stream result. Use a consistent clock and UTC for the scanner. Set StreamMaxLength, MaxFileSize, and MaxScanSize to cover the 10 MiB application upload cap and allow enough room for scanning expected document contents. Enable alerts for scan-limit exceedance and encrypted documents so unscannable inputs fail closed. Have the platform owner verify file retention and antivirus behavior for encrypted and composite receipts before enabling uploads.

Set PHP upload_max_filesize to at least 10M and post_max_size to at least 12M, and verify the matching Apache, HostForge and Cloudflare request-body limits. Allow the request to complete within PHP, Apache and edge gateway timeouts, with headroom for the application timeout. Outbound evidence remains limited to 10,000,000 bytes. Mount availability, private storage durability, scanner connectivity and correct edge behavior must be verified before setting FINANCE_EXPENSE_READINESS_VERIFIED=true. Keep preparation and delivery off if suitable HostForge storage or a private scanner socket cannot be provided.

## Evidence host and caching

Configure APP_URL as https://fleet.djnrmhs.com and APP_DEBUG=false. At the last trusted ingress, preserve the approved Host, overwrite any client-supplied forwarded host and scheme, and restrict direct origin access. Supply only the observed trusted ingress peer addresses. Every worker must share the same APP_KEY and use synchronized clocks. Preserve the signed request target and query string at the origin; do not reorder or rewrite its parameters. Keep the evidence path outside login redirects and browser challenges that prevent Finance from downloading. Use a narrow exception if the edge currently imposes those challenges.

In Cloudflare Cache Rules, set **Cache eligibility → Bypass cache** for this expression. Position it so no later cache rule overrides the bypass.

    (http.host eq "fleet.djnrmhs.com" and (
      http.request.uri.path eq "/api/v1/integrations/finance/evidence" or
      starts_with(http.request.uri.path, "/api/v1/integrations/finance/evidence/")
    ))

The expression matches every query-string variant. No Worker, Cache Everything rule, transform, or intermediary should cache evidence success or error responses. Verify Cache-Control contains private and no-store. Verify requests through the actual edge do not become cache hits, including malformed and expired links. Do not distribute valid signed URLs while testing.

Exclude this route from full-URL logs and traces in Cloudflare, the HostForge proxy, Apache, APM and analytics. For Apache access logs, use a path-only format such as %m %U %>s for this route (never %r, %q or the Referer), or omit this route with a SetEnvIf Request_URI condition and CustomLog env=!finance_evidence. Verify the actual Apache virtual host and upstream proxy use the intended settings. Check logs with a dummy query marker before enabling delivery. Verify that request bodies and auth headers are redacted for outbound Finance client telemetry. The application keeps receipt URLs out of the local expense operation and browser and returns private/no-store headers itself.

Reference documentation: [Cloudflare cache bypass](https://developers.cloudflare.com/cache/how-to/cache-rules/settings/) and [ClamD protocol](https://docs.clamav.net/manual/Usage/ClamdProtocol.html).

## Migration, backups, and rollback

1. Keep expense features disabled. Verify the deployed commit, all existing migration status, and health. Take a consistent encrypted database backup and an immutable snapshot of the private receipt volume. Keep the corresponding APP_KEY available to the restore process through the secret manager. Test restore with both backups and verify stored SHA-256 checksums.
2. Apply the three additive Finance expense migrations with php artisan migrate --force --no-interaction in the approved deployment process. Inspect php artisan migrate:status --no-interaction. The new workflow schema backfills active receipt claims and keeps old snapshots and identity columns. Resolve any pre-existing duplicate or invalid legacy identities before migrating. The new migration transfers active uniqueness to the dedicated receipt-claim table. Keep expense workers quiescent during the migration.
3. Refresh Laravel configuration on every replica under the injected runtime environment and verify effective flags without displaying secrets. Verify scanner, storage, edge controls and authorization. Prepare only a legitimate invoice with the Finance team. Do not use synthetic records in production.
4. During the separately authorized activation, obtain the dedicated key, confirm Finance has enabled its expense endpoints, verify connectivity within the approved scope, then enable only the necessary capabilities for the first authorized invoice. Verify SUBMITTED and the receipt copy with Finance. Confirm there was no immediate AP bill, journal, commitment, voucher, or payment.
5. To stop activity, turn off preparation, status read, writes and evidence delivery as appropriate. Refresh effective configuration on every replica and drain in-flight requests. Reconcile any ambiguous operation with Finance using its permanent ID and original revision. Preserve receipts, operation records and claims. After provider activity, prefer a forward fix or code rollback with feature flags off and the schema retained. The workflow migration refuses rollback after v1 validation snapshots, intents, observations or checkpoints exist.

## Fleet retry and synchronization behavior

One confirmation freezes the actor, validation timestamp, amount, revision and evidence checksum. Signed URLs are regenerated per eligible attempt and excluded from the semantic digest. Finance's fingerprint is retained as provider metadata. A request gets one initial write and at most one reconciled resend. Reconciliation permits up to four detail lookups and respects in-progress delays and the shared rate limit. A documented authenticated NOT_FOUND can authorize resending an initial submission. A correction or cancellation requires a valid detail response proving its action has not yet been applied. A checksum mismatch keeps the evidence and original identity. An authorized operator may confirm the delivery problem was investigated and corrected before the single reconciled resend. Idempotency and duplicate-receipt conflicts go to Finance for manual review.

Manual status synchronization processes up to three list pages in a 90-second run, with page size 50. It durably records cursor and inclusive anchor, checks repeated cursors and uses the detail endpoint for abbreviated observations. The watermark progresses only from processed list timestamps, so an abbreviated list may replay the same boundary. Matching observations are deduplicated by provider sequence. Fleet stores only recognized local expenses available to the authorized operator.

Fleet holds unexplained differences between the operational refuel date and receipt date. It sends the verified receipt date and keeps both dates locally. Decimal tolerance is inclusive at PHP 0.05 using unrounded product arithmetic. Finance hard-blocks its documented duplicate receipt claims and matching AP bills, while petty cash matches are reviewer warnings. Fleet's local receipt matching covers Fleet data available to it and does not attest to external coverage.
