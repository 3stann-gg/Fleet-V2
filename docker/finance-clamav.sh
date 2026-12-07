#!/bin/sh
set -eu

[ "${FINANCE_EXPENSE_CLAMAV_SOCKET:-}" = /run/finance-clamav/clamd.sock ] || exit 0

container_memory_sufficient() {
    # The paths below apply to a private cgroup namespace. Refuse ambiguous limits.
    if [ -r /sys/fs/cgroup/memory.max ]; then
        grep -qx '0::/' /proc/self/cgroup \
            && awk 'NR == 1 && $1 ~ /^[0-9]+$/ && $1 >= 3221225472 { sufficient = 1 }
                END { exit !sufficient }' /sys/fs/cgroup/memory.max
    else
        grep -Eq '^[0-9]+:([^:]*,)?memory(,[^:]*)?:/$' /proc/self/cgroup \
            && awk '$1 == "hierarchical_memory_limit" && $2 >= 3221225472 && $2 < 2^60 { sufficient = 1 }
                END { exit !sufficient }' /sys/fs/cgroup/memory/memory.stat
    fi
}

if ! container_memory_sufficient; then
    echo 'Embedded Finance ClamAV is disabled: the container must report a memory limit of at least 3 GiB.' >&2
    exit 0
fi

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
