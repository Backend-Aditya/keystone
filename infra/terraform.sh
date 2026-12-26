#!/usr/bin/env bash
# Runs Terraform in Docker, in one of the folders here:
#
#   infra/terraform.sh environments/staging plan
#
# AWS credentials come from the environment or ~/.aws. "init" finds the bucket of the state by itself.
set -euo pipefail

folder=${1:?Name a folder, such as environments/staging}
shift
export MSYS_NO_PATHCONV=1
infra=$(cd "$(dirname "$0")" && (pwd -W 2>/dev/null || pwd))
home=$(cd ~ && (pwd -W 2>/dev/null || pwd))
options=(--rm --volume "$infra:/infra" --volume keystone-terraform:/cache --workdir "/infra/$folder"
    --env TF_PLUGIN_CACHE_DIR=/cache --env TF_IN_AUTOMATION=1)

if [ -t 0 ]; then
    options+=(--interactive --tty)
fi

if [ -d ~/.aws ]; then
    options+=(--volume "$home/.aws:/root/.aws:ro")
fi

for name in AWS_PROFILE AWS_REGION AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY AWS_SESSION_TOKEN TF_VAR_image TF_VAR_alarm_email TF_VAR_region; do
    options+=(--env "$name")
done

if [ "${1:-}" = init ] && [[ $folder == environments/* ]] && [ -n "${STATE_BUCKET:-}" ]; then
    set -- "$@" "-backend-config=bucket=$STATE_BUCKET" "-backend-config=region=${AWS_REGION:-ap-south-1}"
fi

exec docker run "${options[@]}" hashicorp/terraform:1.17.3 "$@"
