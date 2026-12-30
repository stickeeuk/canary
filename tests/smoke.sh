#!/usr/bin/env bash

set -euo pipefail

cd "$(dirname "$0")/.."
canary="$PWD/bin/canary"

php -l "$canary"
find src dist -type f -name '*.php' -print0 | xargs -0 -n 1 php -l
php "$canary" --help | grep -F 'Usage: canary init'

project_dir="$(mktemp -d)"
trap 'rm -rf -- "$project_dir"' EXIT
cd "$project_dir"
printf '%s\n' '{}' > composer.json

php "$canary" init --phpstan

for config in phpstan.dist.neon phpstan.ci.neon pint.dist.json rector.dist.php; do
    if [[ ! -s "$config" ]]; then
        printf 'Missing or empty config: %s\n' "$config" >&2
        exit 1
    fi
done
