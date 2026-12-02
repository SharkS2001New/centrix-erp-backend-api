#!/usr/bin/env bash
set -euo pipefail

export COMPOSER_MAX_PARALLEL_HTTP=4
max_attempts=4
attempt=1

while (( attempt <= max_attempts )); do
  set +e
  output="$(composer install --no-interaction --prefer-dist --no-progress 2>&1)"
  status=$?
  set -e
  printf '%s\n' "$output"

  if (( status == 0 )); then
    exit 0
  fi

  if ! grep -Eqi 'HTTP/[0-9.]+[[:space:]]+(429|502|503|504)|Too Many Requests' <<<"$output"; then
    exit "$status"
  fi

  if (( attempt == max_attempts )); then
    echo "::error::Composer install failed after ${max_attempts} attempts due to transient download errors."
    exit "$status"
  fi

  sleep_for=$((attempt * 15))
  echo "Composer download was rate limited or unavailable (attempt ${attempt}/${max_attempts}); retrying in ${sleep_for}s..."
  sleep "$sleep_for"
  attempt=$((attempt + 1))
done
