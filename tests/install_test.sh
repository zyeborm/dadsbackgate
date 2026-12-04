#!/usr/bin/env bash
# Exercise the real installer against temporary paths; never touch a live deployment.
set -euo pipefail
[[ $EUID == 0 ]] || { echo 'Run as root (ownership checks)' >&2; exit 1; }
worker=${1:-www-data}
id "$worker" >/dev/null
base=$(mktemp -d)
trap 'rm -rf -- "$base"' EXIT
chmod 0755 "$base"
src=$(cd "$(dirname "$0")/.." && pwd)
mkdir -p "$base/src/deploy" "$base/src/public" "$base/src/app" "$base/web" "$base/private/vendor"
chmod 0755 "$base/private" "$base/private/vendor"
printf '<?php\n' > "$base/private/vendor/autoload.php"
cp "$src/public/index.php" "$src/public/.htaccess" "$base/src/public/"
cp "$src/app/bridge.php" "$src/app/config.example.php" "$base/src/app/"
sed "s|/opt/vapourforge-mqtt|$base/private|g" "$src/deploy/install.sh" > "$base/src/deploy/install.sh"
printf '<?php exit(1);\n' > "$base/src/deploy/setup.php"
if bash "$base/src/deploy/install.sh" "$base/web" "$worker"; then
    echo 'Expected simulated setup failure' >&2; exit 1
fi
cmp "$src/public/index.php" "$base/web/google-home/index.php"
cmp "$src/public/.htaccess" "$base/web/google-home/.htaccess"
printf 'private-config-marker\n' > "$base/private/google-home/config/test.php"
mkdir "$base/private/google-home/data/test"
printf 'existing-token-state\n' > "$base/private/google-home/data/test/state.json"
before=$(sha256sum "$base/private/google-home/config/test.php" "$base/private/google-home/data/test/state.json")
rm "$base/web/google-home/index.php" "$base/web/google-home/.htaccess"
bash "$base/src/deploy/install.sh" --upgrade "$base/web" "$worker"
[[ "$before" == "$(sha256sum "$base/private/google-home/config/test.php" "$base/private/google-home/data/test/state.json")" ]]
cmp "$src/public/index.php" "$base/web/google-home/index.php"
cmp "$src/public/.htaccess" "$base/web/google-home/.htaccess"
[[ $(stat -c '%a:%U:%G' "$base/private/google-home/config/test.php") == "640:root:$worker" ]]
[[ $(stat -c '%a:%U:%G' "$base/private/google-home/data/test/state.json") == "600:$worker:$worker" ]]
runuser -u "$worker" -- test -r "$base/private/google-home/app/bridge.php"
runuser -u "$worker" -- test -r "$base/private/google-home/config/test.php"
runuser -u "$worker" -- test -w "$base/private/google-home/data/test"
if bash "$base/src/deploy/install.sh" "$base/web" "$worker"; then
    echo 'Expected existing installation refusal' >&2; exit 1
fi
echo 'PASS: public/hidden files survive setup failure; upgrade repairs permissions and preserves config/state; fresh install refuses overwrite'
