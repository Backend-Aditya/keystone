#!/usr/bin/env bash
# Tests infra/deploy.sh without AWS. Needs bash and jq.
set -euo pipefail

cd "$(dirname "$0")/../.."
export PATH="$PWD/tests/deploy/bin:$PATH" POLL_SECONDS=0
OLD='registry/keystone@sha256:old' NEW='registry/keystone@sha256:new'
workers='relay consumer-activity consumer-usage consumer-notifications consumer-audit scheduler'
failures=0

# A running environment, in which every service has the old version.
setup() {
    FAKE_AWS=$(mktemp -d)
    export FAKE_AWS
    unset FAILING_TASK FAILING_SERVICE RUNNING_TASK SLOW_TASK MAX_POLLS
    echo 2 >"$FAKE_AWS/minimum"
    : >"$FAKE_AWS/log"

    for part in web $workers migrate prepare; do
        name="keystone-test-$part"
        jq -n --arg family "$name" --arg image "$OLD" '{family: $family, cpu: "256", containerDefinitions: [{name: "app", image: $image, stopTimeout: 120}, {name: "pgbouncer", image: "pgbouncer:1"}]}' >"$FAKE_AWS/$name:1.json"
        echo 1 >"$FAKE_AWS/$name.latest"
        echo "arn:task-definition/$name:1" >"$FAKE_AWS/$name.definition"
        echo 1 >"$FAKE_AWS/$name.desired"
    done
    echo 4 >"$FAKE_AWS/keystone-test-web.desired"
}

deploy() { status=0; output=$(bash infra/deploy.sh keystone-test "$NEW" 2>&1) || status=$?; }
changes() { grep -v '^register' "$FAKE_AWS/log" || true; }

check() {
    if [ "$2" = "$3" ]; then
        echo "ok   $1"
    else
        failures=$((failures + 1))
        printf 'FAIL %s\n--- expected\n%s\n--- got\n%s\n--- output\n%s\n' "$1" "$2" "$3" "${output:-}"
    fi
}

everything="run keystone-test-migrate
$(for worker in $workers; do echo "update keystone-test-$worker"; done)
update keystone-test-web"

setup; deploy
check 'migrates, then releases the workers, then the web service' "0
$everything" "$status
$(changes)"
check 'changes only the image of the app' '["registry/keystone@sha256:new","pgbouncer:1"]' "$(grep 'register keystone-test-web ' "$FAKE_AWS/log" | cut -d' ' -f3)"
check 'shows what the migration printed' 1 "$(grep -c 'output of the task' <<<"$output")"

: >"$FAKE_AWS/log"; deploy
check 'does nothing when the version already runs' '0 ' "$status $(cat "$FAKE_AWS/log")"

FORCE=1 deploy
check 'releases the same version again on request, for new settings' "0
$everything" "$status
$(changes)"

setup; export FAILING_TASK=keystone-test-migrate; deploy
check 'releases nothing after a failed migration' '1 run keystone-test-migrate' "$status $(changes)"

setup; export FAILING_SERVICE=keystone-test-web; deploy
check 'fails when AWS returns to the old web version' '1 update keystone-test-web' "$status $(changes | tail -1)"
check 'says that the old version still serves' 1 "$(grep -c 'old version' <<<"$output")"

setup; export FAILING_SERVICE=keystone-test-consumer-usage; deploy
check 'leaves the web service alone when a worker fails' '1 0' "$status $(grep -c 'update keystone-test-web' "$FAKE_AWS/log" || true)"

unset FAILING_SERVICE; : >"$FAKE_AWS/log"; deploy
check 'continues after a failure with what is missing' '0 run keystone-test-migrate update keystone-test-consumer-usage update keystone-test-web' "$status $(changes | tr '\n' ' ' | sed 's/ $//')"

setup; for part in web $workers; do echo 0 >"$FAKE_AWS/keystone-test-$part.desired"; done; deploy
check 'prepares the database and starts the tasks the first time' 'run keystone-test-prepare
run keystone-test-migrate
update keystone-test-relay to 1 tasks
update keystone-test-web to 2 tasks' "$(changes | grep -E 'run|relay|web')"

# Terraform's scaling target can start web tasks before the first release.
setup; for part in $workers; do echo 0 >"$FAKE_AWS/keystone-test-$part.desired"; done; deploy
check 'prepares the database even if AWS already tries to start web tasks' 1 "$(grep -c 'run keystone-test-prepare' "$FAKE_AWS/log" || true)"

setup; export SLOW_TASK=5; deploy
check 'waits for a long migration' "0
$everything" "$status
$(changes)"

setup; export SLOW_TASK=5 MAX_POLLS=3; deploy
check 'releases nothing while a migration still runs' '1 run keystone-test-migrate' "$status $(changes)"

setup; export RUNNING_TASK=keystone-test-migrate; deploy
check 'never starts a second migration beside a running one' '1 ' "$status $(changes)"

# As after a cancelled workflow: the service already names the new version, but AWS may still undo it.
setup; deploy; for outcome in ROLLBACK_SUCCESSFUL IN_PROGRESS; do
    echo "$outcome" >"$FAKE_AWS/keystone-test-web.outcome"; : >"$FAKE_AWS/log"; export MAX_POLLS=6; deploy
    check "does not trust a release that is $outcome" 'update keystone-test-web' "$(changes | tail -1)"
done

setup; NEW='registry/keystone:latest' ; deploy
check 'refuses an image without a digest' 1 "$status"

exit $((failures > 0))
