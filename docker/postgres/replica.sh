#!/bin/sh
# Copies the primary on the first start, then follows it.
set -e

if [ ! -s "$PGDATA/PG_VERSION" ]; then
    # Also removes what an interrupted copy left behind.
    find "$PGDATA" -mindepth 1 -delete
    pg_basebackup --host=postgres --username=keystone_replication --pgdata="$PGDATA" \
        --slot=replica --wal-method=stream --write-recovery-conf --checkpoint=fast
    chmod 0700 "$PGDATA"
fi

exec postgres -c hot_standby=on
