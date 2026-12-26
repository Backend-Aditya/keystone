#!/usr/bin/env bash
# Runs an older image on the database of the current code, and fails if anything stops working:
#
#   tests/load/compatibility.sh IMAGE
#
# During a release the running version meets the next version's schema. Run prepare.sh once before.
set -euo pipefail

export APP_IMAGE=${1:?Name the image of the running version}
APP_EVENTS_TOPIC="compatibility.$(date +%s)"
export MSYS_NO_PATHCONV=1 APP_DB_DATABASE=keystone_load APP_EVENTS_TOPIC COMPOSE_PROGRESS=quiet
cd "$(dirname "$0")/../.."

services='app relay consumer-activity consumer-usage consumer-notifications consumer-audit'
failed=1

stop() {
    if [[ $failed == 1 ]]; then
        # shellcheck disable=SC2086
        docker compose --profile app logs --tail 25 $services >&2 || true
    fi

    # shellcheck disable=SC2086
    docker compose --profile app rm --stop --force $services >/dev/null
    docker compose exec -T redpanda rpk topic delete "$APP_EVENTS_TOPIC" "$APP_EVENTS_TOPIC.dlq" >/dev/null || true
}
trap stop EXIT

# shellcheck disable=SC2086
docker compose --profile app up --detach --no-build --no-deps --wait $services
php tests/load/compatibility.php "http://127.0.0.1:${APP_PORT:-8090}"
failed=0
