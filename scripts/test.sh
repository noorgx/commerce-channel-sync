#!/usr/bin/env bash
# Run the Pest suite in the tooling image on the compose network (MySQL and Valkey must be up).
set -euo pipefail
cd "$(dirname "$0")/.."
export MSYS_NO_PATHCONV=1
here=$(pwd -W 2>/dev/null || pwd)
docker image inspect sync-dev >/dev/null 2>&1 || docker build -q -t sync-dev -f docker/dev.Dockerfile docker >/dev/null
docker run --rm --network channel-sync_default -v "$here:/app" -w /app sync-dev ./vendor/bin/pest "$@"
