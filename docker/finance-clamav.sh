#!/bin/sh
set -eu

[ "${FINANCE_EXPENSE_CLAMAV_SOCKET:-}" = /run/finance-clamav/clamd.sock ] || exit 0

case "$1" in
    freshclam)
        exec /usr/bin/freshclam --daemon --config-file=/etc/clamav/finance-freshclam.conf
        ;;
    clamd)
        have_signatures() {
            for database in main daily bytecode; do
                [ -s "/var/lib/clamav/$database.cvd" ] || [ -s "/var/lib/clamav/$database.cld" ] || return 1
            done
        }

        # Wait for the single updater to seed a fresh image without blocking Fleet.
        remaining=900
        until have_signatures; do
            if [ "$remaining" -eq 0 ]; then
                echo 'Finance clamd startup timed out waiting for signatures.' >&2
                exit 1
            fi
            sleep 5
            remaining=$((remaining - 5))
        done
        exec /usr/sbin/clamd --config-file=/etc/clamav/finance-clamd.conf
        ;;
    *)
        exit 2
        ;;
esac
