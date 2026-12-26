#!/usr/bin/env bash
# Compares the speed of two images, and fails if the second is clearly slower or answers wrongly:
#
#   tests/load/compare.sh BEFORE_IMAGE AFTER_IMAGE
#
# Run prepare.sh once before.
set -euo pipefail

before=${1:?Name the image to compare with}
after=${2:?Name the image to test}
export MSYS_NO_PATHCONV=1 APP_DB_DATABASE=keystone_load OCTANE_WORKERS=${OCTANE_WORKERS:-4}
cd "$(dirname "$0")/../.."
load=$(cd tests/load && (pwd -W 2>/dev/null || pwd))

stop() {
    docker rm --force keystone-load-before keystone-load-after >/dev/null 2>&1 || true
}
trap stop EXIT
stop

# BEFORE_TELEMETRY and AFTER_TELEMETRY turn telemetry on for one side, to measure what it costs.
APP_IMAGE=$before TELEMETRY_ENABLED=${BEFORE_TELEMETRY:-false} \
    docker compose --profile app run --detach --no-deps --name keystone-load-before app >/dev/null
APP_IMAGE=$after TELEMETRY_ENABLED=${AFTER_TELEMETRY:-false} \
    docker compose --profile app run --detach --no-deps --name keystone-load-after app >/dev/null

for name in keystone-load-before keystone-load-after; do
    for _ in $(seq 60); do
        [[ $(docker inspect --format '{{.State.Health.Status}}' "$name") == healthy ]] && continue 2
        sleep 1
    done

    echo "$name did not start:" >&2
    docker logs --tail 50 "$name" >&2
    exit 1
done

result=$(docker run --rm --network keystone_default -v "$load:/load:ro" -e DURATION="${DURATION:-45s}" \
    -e BEFORE_URL=http://keystone-load-before:8000 -e AFTER_URL=http://keystone-load-after:8000 \
    grafana/k6:2.4.0 run --quiet /load/compare.js)
echo "$result"
[[ $result == *"OK: "* ]]
