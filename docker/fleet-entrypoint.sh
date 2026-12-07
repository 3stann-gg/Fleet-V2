#!/bin/sh
set -eu

receipt_parent=/var/www/html/storage/app
receipt_root=$receipt_parent/finance-receipts

initialize_receipts() {
    if [ -L /var/www/html/storage ] || [ -L "$receipt_parent" ] || [ -L "$receipt_root" ]; then
        return 1
    fi
    if [ ! -d "$receipt_parent" ]; then
        install -d -o www-data -g www-data -m 0755 "$receipt_parent" || return 1
    fi
    # The volume mount may hide the directory and mode baked into the image.
    install -d -o www-data -g www-data -m 0700 "$receipt_root"
}

if [ "${FINANCE_EXPENSE_RECEIPT_STORAGE_DRIVER:-local}" = local ] && ! initialize_receipts; then
    echo 'Fleet could not initialize the private Finance receipt directory.' >&2
    export FINANCE_EXPENSE_READINESS_VERIFIED=false
fi

if [ "${FINANCE_EXPENSE_CLAMAV_SOCKET:-}" = /run/finance-clamav/clamd.sock ]; then
    if [ -L /run/finance-clamav ] || [ -L /var/lib/clamav ] \
        || ! install -d -o clamav -g clamav -m 0750 /run/finance-clamav /var/lib/clamav \
        || [ -L /run/finance-clamav/tmp ] \
        || ! install -d -o clamav -g clamav -m 0700 /run/finance-clamav/tmp; then
        echo 'Fleet could not initialize the private ClamAV directories.' >&2
        export FINANCE_EXPENSE_CLAMAV_SOCKET=
        export FINANCE_EXPENSE_READINESS_VERIFIED=false
    fi
fi

exec /usr/local/bin/docker-php-entrypoint "$@"
