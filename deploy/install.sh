#!/usr/bin/env bash
set -euo pipefail
[[ $EUID == 0 ]] || { echo 'Run with sudo' >&2; exit 1; }
[[ $# == 2 && -d $1 ]] || { echo 'Usage: sudo bash deploy/install.sh DOCUMENT_ROOT PHP_USER' >&2; exit 1; }
web=$(realpath "$1")
worker=$2
id "$worker" >/dev/null
getent group "$worker" >/dev/null
src=$(cd "$(dirname "$0")/.." && pwd)
root=/opt/vapourforge-mqtt/google-home
[[ -r /opt/vapourforge-mqtt/vendor/autoload.php ]] || { echo 'Existing MQTT autoload.php missing' >&2; exit 1; }
[[ ! -e "$web/google-home/index.php" && ! -e "$web/google-home/.htaccess" && ! -e "$root/app/bridge.php" ]] || { echo 'Bridge already installed; inspect existing files before upgrading.' >&2; exit 1; }
php -r 'exit(PHP_VERSION_ID>=80100?0:1);' || { echo 'PHP 8.1 or later required' >&2; exit 1; }
install -d -m 0750 -o root -g "$worker" "$root" "$root/app" "$root/config" "$root/data"
php "$src/deploy/setup.php"
# All project directories/configs are private; the worker may write only state.
find "$root/config" -maxdepth 1 -type f -name '*.php' -exec chown root:"$worker" {} + -exec chmod 0640 {} +
find "$root/data" -mindepth 1 -maxdepth 1 -type d -exec chown "$worker":"$worker" {} + -exec chmod 0700 {} +
install -m 0640 -o root -g "$worker" "$src/app/bridge.php" "$root/app/bridge.php"
install -d -m 0755 "$web/google-home"
install -m 0644 "$src/public/index.php" "$src/public/.htaccess" "$web/google-home/"
echo 'Installed. Check the project health URL over HTTPS; see README.md.'
