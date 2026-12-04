#!/usr/bin/env bash
set -euo pipefail
[[ $EUID == 0 ]] || { echo 'Run with sudo' >&2; exit 1; }
upgrade=false
if [[ ${1:-} == --upgrade ]]; then upgrade=true; shift; fi
[[ $# == 2 && -d $1 ]] || { echo 'Usage: sudo bash deploy/install.sh [--upgrade] DOCUMENT_ROOT PHP_USER' >&2; exit 1; }
web=$(realpath "$1")
worker=$2
id "$worker" >/dev/null
getent group "$worker" >/dev/null
src=$(cd "$(dirname "$0")/.." && pwd)
root=/opt/vapourforge-mqtt/google-home
[[ -r /opt/vapourforge-mqtt/vendor/autoload.php ]] || { echo 'Existing MQTT autoload.php missing' >&2; exit 1; }
if ! "$upgrade"; then
    [[ ! -e "$web/google-home/index.php" && ! -e "$web/google-home/.htaccess" && ! -e "$root/app/bridge.php" ]] || { echo 'Bridge already installed; use --upgrade to repair files/permissions without changing configuration.' >&2; exit 1; }
fi
for file in app/bridge.php public/index.php public/.htaccess deploy/setup.php app/config.example.php; do
    [[ -r "$src/$file" ]] || { echo "Missing source file: $file" >&2; exit 1; }
done
php -r 'exit(PHP_VERSION_ID>=80100?0:1);' || { echo 'PHP 8.1 or later required' >&2; exit 1; }
install -d -m 0750 -o root -g "$worker" "$root" "$root/app" "$root/config" "$root/data"
# Deploy public files before interactive setup, which may fail or be interrupted.
install -m 0640 -o root -g "$worker" "$src/app/bridge.php" "$root/app/bridge.php"
install -d -m 0755 "$web/google-home"
install -m 0644 "$src/public/index.php" "$web/google-home/index.php"
install -m 0644 "$src/public/.htaccess" "$web/google-home/.htaccess"
if ! "$upgrade"; then php "$src/deploy/setup.php"; fi
# All project directories/configs are private; the worker may write only state.
find "$root/config" -maxdepth 1 -type f -name '*.php' -exec chown root:"$worker" {} + -exec chmod 0640 {} +
find "$root/data" -mindepth 1 -type d -exec chown "$worker":"$worker" {} + -exec chmod 0700 {} +
find "$root/data" -type f -exec chown "$worker":"$worker" {} + -exec chmod 0600 {} +
runuser -u "$worker" -- test -r /opt/vapourforge-mqtt/vendor/autoload.php || { echo 'PHP worker cannot read MQTT autoload.php' >&2; exit 1; }
echo 'Installed. Check the project health URL over HTTPS; see README.md.'
