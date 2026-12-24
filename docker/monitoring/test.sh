#!/usr/bin/env bash
# Checks and tests the alert rules with the Prometheus that runs them.
set -euo pipefail
cd "$(dirname "$0")"
export MSYS_NO_PATHCONV=1
directory=$(pwd -W 2>/dev/null || pwd)
image=$(sed -n 's/.*image: \(grafana\/otel-lgtm:.*\)/\1/p' ../../compose.yaml)

docker run --rm -v "$directory:/rules:ro" -w /rules --entrypoint sh "$image" -c '
    promtool=/otel-lgtm/prometheus/promtool
    $promtool check rules rules.yaml && $promtool test rules rules.test.yaml'
