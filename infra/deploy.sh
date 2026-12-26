#!/usr/bin/env bash
# Releases an image to an environment that Terraform has created:
#
#   infra/deploy.sh keystone-staging 123456789012.dkr.ecr.ap-south-1.amazonaws.com/keystone@sha256:...
#
# First the migrations, then the workers, so that they know a new event before the first one is sent, and then the web
# service, blue-green. AWS returns to the old version by itself when the new one is unhealthy, slow or answers with
# errors. If anything fails, this stops there and ends with an error. Running it again continues with what is missing.
#
# FORCE=1 releases an image that already runs, so that new settings from Terraform are used.
# PREPARE=1 creates the database roles again, with the passwords that Secrets Manager holds now.
set -euo pipefail

name=${1:?Name the environment, such as keystone-staging}
image=${2:?Name the image, by digest}
workers=(relay consumer-activity consumer-usage consumer-notifications consumer-audit scheduler)
poll=${POLL_SECONDS:-15}

if [[ $image != *@sha256:* ]]; then
    echo 'Refer to the image by digest: a tag can change.' >&2
    exit 1
fi

aws_json() { aws "$@" --output json; }

# image_of TASK_DEFINITION
image_of() {
    aws_json ecs describe-task-definition --task-definition "$1" | jq -r '.taskDefinition.containerDefinitions[] | select(.name == "app").image'
}

# register PART: copies the newest definition, which has Terraform's newest settings, with the new image.
register() {
    local definition
    definition=$(aws_json ecs describe-task-definition --task-definition "$name-$1" | jq -c --arg image "$image" '.taskDefinition
        | del(.taskDefinitionArn, .revision, .status, .requiresAttributes, .compatibilities, .registeredAt, .registeredBy, .deregisteredAt)
        | (.containerDefinitions[] | select(.name == "app").image) = $image')
    aws_json ecs register-task-definition --cli-input-json "$definition" | jq -r .taskDefinition.taskDefinitionArn
}

# run PART: runs a task that ends by itself, and fails if it does.
run() {
    local definition task tasks code running
    running=$(aws_json ecs list-tasks --cluster "$name" --family "$name-$1" | jq -r '.taskArns[0] // empty')

    # An earlier workflow may have given up on it, but AWS has not.
    if [ -n "$running" ]; then
        echo "$1 still runs, as $running. Wait until it ends." >&2
        return 1
    fi

    echo "Running $1"
    definition=$(register "$1")
    task=$(aws_json ecs run-task --cluster "$name" --launch-type FARGATE --task-definition "$definition" --network-configuration "$network" | jq -r '.tasks[0].taskArn // empty')

    if [ -z "$task" ]; then
        echo "AWS did not start $1." >&2
        return 1
    fi

    # Not with "aws ecs wait", which gives up after 10 minutes.
    for _ in $(seq "${MAX_POLLS:-240}"); do
        tasks=$(aws_json ecs describe-tasks --cluster "$name" --tasks "$task")
        [ "$(jq -r '.tasks[0].lastStatus' <<<"$tasks")" != STOPPED ] || break
        sleep "$poll"
    done

    if [ "$(jq -r '.tasks[0].lastStatus' <<<"$tasks")" != STOPPED ]; then
        echo "$1 still runs after a long time, as $task. Release again when it has ended." >&2
        return 1
    fi

    aws_json logs get-log-events --log-group-name "/aws/ecs/$name-$1/app" --log-stream-name "ecs/app/${task##*/}" --start-from-head |
        jq -r '.events[].message' || echo 'It printed nothing.'
    code=$(jq -r '.tasks[0].containers[] | select(.name == "app").exitCode // "none"' <<<"$tasks")

    if [ "$code" != 0 ]; then
        echo "$1 failed (exit code $code): $(jq -r '.tasks[0].stoppedReason' <<<"$tasks")" >&2
        return 1
    fi
}

latest_deployment() {
    aws_json ecs list-service-deployments --cluster "$name" --service "$name-$1" | jq -r '.serviceDeployments | sort_by(.createdAt) | last | "\(.serviceDeploymentArn // "none") \(.status // "none")"'
}

minimum_web_tasks() {
    aws_json application-autoscaling describe-scalable-targets --service-namespace ecs --resource-ids "service/$name/$name-web" | jq '.ScalableTargets[0].MinCapacity // 1'
}

declare -A before=()

# start PART
start() {
    local definition count=()
    echo "Releasing $1"
    definition=$(register "$1")
    before[$1]=$(latest_deployment "$1" | cut -d' ' -f1)

    # Only the first time. Later, the autoscaling decides.
    if [ "$(jq -r --arg name "$name-$1" '.services[] | select(.serviceName == $name).desiredCount' <<<"$services")" = 0 ]; then
        count=(--desired-count "$([ "$1" = web ] && minimum_web_tasks || echo 1)")
    fi

    aws_json ecs update-service --cluster "$name" --service "$name-$1" --task-definition "$definition" "${count[@]}" >/dev/null
}

# finish PART: waits until AWS calls the release successful, or has undone it.
finish() {
    local arn status

    # The timeout of the workflow ends this too, and AWS then carries on by itself.
    for _ in $(seq "${MAX_POLLS:-240}"); do
        read -r arn status <<<"$(latest_deployment "$1")"

        # Right after an update, AWS may still show only the previous one, which was successful.
        if [ "$arn" != "${before[$1]}" ]; then
            case $status in
                SUCCESSFUL)
                    echo "$1 runs the new version"
                    return 0
                    ;;
                STOPPED | ROLLBACK_SUCCESSFUL | ROLLBACK_FAILED)
                    echo "$1 was not released ($status). $([ "$status" = ROLLBACK_SUCCESSFUL ] && echo 'The old version still serves.' || echo 'Look at the service now.')" >&2
                    return 1
                    ;;
            esac
        fi

        sleep "$poll"
    done

    echo "$1 was still not released after a long time." >&2
    return 1
}

services=$(aws_json ecs describe-services --cluster "$name" --services "${workers[@]/#/$name-}" "$name-web")
network=$(jq -c '.services[] | select(.serviceName | endswith("-web")).networkConfiguration' <<<"$services")
outdated=()

for part in "${workers[@]}" web; do
    IFS=$'\t' read -r definition desired <<<"$(jq -r --arg name "$name-$part" '.services[] | select(.serviceName == $name) | [.taskDefinition, .desiredCount] | @tsv' <<<"$services")"

    if [ -z "$definition" ]; then
        echo "There is no service $name-$part. Create the environment with Terraform first." >&2
        exit 1
    fi

    if [ "${FORCE:-}" = 1 ] || [ "$desired" = 0 ] || [ "$(image_of "$definition")" != "$image" ] ||
        # A release that AWS has not finished, or has undone.
        [ "$(latest_deployment "$part" | cut -d' ' -f2)" != SUCCESSFUL ]; then
        outdated+=("$part")
    fi
done

if [ ${#outdated[@]} = 0 ]; then
    echo "$name already runs $image"
    exit 0
fi

# The workers tell whether this is the first release: the autoscaling may already have started web tasks.
if [ "${PREPARE:-}" = 1 ] || [ "$(jq '[.services[] | select(.serviceName | endswith("-web") | not).desiredCount] | add' <<<"$services")" = 0 ]; then
    run prepare
fi

run migrate

for part in "${outdated[@]}"; do
    [ "$part" = web ] || start "$part"
done

for part in "${outdated[@]}"; do
    [ "$part" = web ] || finish "$part"
done

if [[ " ${outdated[*]} " == *' web '* ]]; then
    start web
    finish web
fi

echo "$name runs $image"
