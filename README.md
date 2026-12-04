# MQTT Control - Google Home bridge

A small PHP 8.1+ Cloud-to-Cloud integration for an existing MQTT broker. No Home Assistant, daemon, Composer installation or database server is required. The private deployment ZIP supplies site-specific topic defaults; the public source does not contain private site mappings or credentials.

## Deploy

Requirements: an HTTPS Apache vhost with PHP, Apache mod_rewrite and permission to use `Options` and `FileInfo` in `.htaccess` (or equivalent vhost rules), and the existing `/opt/vapourforge-mqtt/vendor/autoload.php` providing `php-mqtt/client`. PHP must be able to reach the local broker. For Nginx, see `deploy/nginx.example.conf`.

Extract the ZIP on the host, then from its top-level directory run:

```sh
sudo bash deploy/install.sh /var/www/html www-data
```

Replace `/var/www/html` with the document root for the target HTTPS vhost and `www-data` with its actual PHP worker group/user (the script expects a user with a matching group). The installer copies only the app and two public files into dedicated directories. It refuses to overwrite an existing project configuration. Enter your existing Google OAuth client secret (or generate one at the prompt), a new linking password, a gate PIN (optional auto-generation), and MQTT credentials. Use a dedicated MQTT user with ACLs for these topics where possible. `deploy/device-defaults.php` supplies the ZIP-specific default prefixes. When installing from GitHub, enter the two MQTT prefixes manually.

For an existing or interrupted installation, repair deployed code and permissions without running setup or replacing credentials/configuration:

```sh
sudo bash deploy/install.sh --upgrade /var/www/vapourforge.com vapourforge-web
```

Use the identity from the site's PHP-FPM pool `user`/`group`, not Apache's user. Public files (including `.htaccess`) are deployed before interactive setup; `--upgrade` can repair a partial installation. Back up deployed code and private configuration/state before upgrading. The repair changes ownership/modes of existing state to the selected worker, preserving its contents.

### Apache/PHP diagnostics and logging

CLI PHP and Apache/FPM may use different users and INI files. Check the vhost's `SetHandler` socket, its FPM pool, PHP version (8.1+), and effective `open_basedir`. If a restriction is configured, allow the private application, state and MQTT vendor paths as well as the webroot; retain the site's isolation. Test private app/config/vendor readability and state writability as the actual worker. Avoid public `phpinfo()` pages.

Configure `log_errors=On`, `display_errors=Off`, and `display_startup_errors=Off` in the site's FPM configuration, with an `error_log` outside the webroot that the worker can write and log rotation preserves. PHP errors may be in this pool log rather than Apache's vhost error log. For this deployment it is `/var/log/php8.5-fpm-vapourforge.log` (0640, owned by `vapourforge-web`, with existing per-site rotation). Keep logs private. The router enables logging and catches bootstrap/configuration failures as well as request errors: clients receive generic JSON HTTP 503; diagnostics include only exception class, source basename and line, never exception messages, traces or request/config values. PHP startup errors before the router executes still depend on the server's logging configuration.

If HTTPS stalls before reaching PHP and Apache reports `MaxRequestWorkers`, inspect active connections. Stalled TLS handshakes can occupy all prefork workers. This host uses `RequestReadTimeout handshake=10` with `mod_reqtimeout`, retaining its existing header/body limits and TLS settings. See [Apache's handshake timeout documentation](https://httpd.apache.org/docs/2.4/mod/mod_reqtimeout.html#requestreadtimeout).

The webroot contains only `google-home/index.php` and `.htaccess`; configuration, OAuth hashes, token hashes, request ledger, and MQTT credentials remain under `/opt/vapourforge-mqtt/google-home`. The installer sets private config root-owned/readable by the PHP worker and state writable by the PHP worker. Do not put private files under the document root. The application assumes one host and a local filesystem supporting flock and atomic rename. Back up the config and private state directory securely. Delete a project's `state.json` while requests are stopped to revoke all links (also resets deduplication and cooldown). Keep normal webserver access logs private; OAuth query strings may contain temporary authorization data.

## Google Developer Console

Use a Cloud-to-Cloud integration, with Gate and Air conditioning unit. For the chosen Google project ID `PROJECT_ID` and HTTPS host `HOST`:

| Field | Value |
|---|---|
| OAuth client ID | `PROJECT_ID` |
| OAuth client secret | value displayed by installer |
| Authorization URL | `https://HOST/google-home/PROJECT_ID/oauth/authorize` |
| Token URL | `https://HOST/google-home/PROJECT_ID/oauth/token` |
| Cloud fulfillment URL | `https://HOST/google-home/PROJECT_ID/fulfillment` |
| Scopes | empty |
| HTTP basic auth for OAuth client | disabled (credentials in form body) |
| App Flip / Local fulfillment | disabled |

Use the actual Google Cloud project ID, not just its display name. The application permits exactly Google's project-specific production and sandbox redirect URIs. Run `curl -fsS https://HOST/google-home/PROJECT_ID/health` to check the router, config and permissions; it does not actuate or test MQTT. Then activate the developer test and link in Google Home. The account-linking page accepts the configured username and password. To use the gate hands-free, explicitly opt out of the spoken PIN on that page after reading the warning. Otherwise the configured PIN is required. Relink to change this preference. Test with the gate in view, and then test Android Auto/locked-phone behavior separately.

## MQTT behavior

Each device has a configurable topic prefix. Publish `Actuate` to `<prefix>/actuate`, non-retained QoS 0. Read `<prefix>/ping` (Unix seconds), and for the AC `<prefix>/monitored` (`On : ADC ...` or `Off : ADC ...`). Pings older than 30 seconds or more than 10 seconds into the future fail closed. The gate ignores the monitored topic and returns availability only; it accepts only `openPercent=100`, not close or partial commands. It sends one pulse and does not claim a physical position. If an open command is actually a toggle, the gate may stop or close depending on its current state. Use it only with the existing controller's safe motion/obstruction logic. The AC sends a pulse only if the retained state differs from the requested state; it then waits for a matching live (non-retained) report. If confirmation is absent it reports an error, not success. It never automatically sends another pulse. Configure the controller's state reporting and safety interlocks independently. There is a 5-second gate and 12-second AC minimum interval between pulses from this bridge. A request-ID/device ledger is persisted before MQTT publication, lasts 24 hours, and prevents duplicate actuation after ambiguous failure or PHP restart. QoS 0 means broker acceptance/physical completion is not guaranteed.

Only applicable AC power control is advertised. There is no temperature control, temperature sensor, or proactive Home Graph Report State; this is a private test integration with on-demand QUERY. Full public certification may require additional traits and Report State. Google may change test-integration policies. The app is configuration-driven: a new project gets its own config, tokens, consent and MQTT mappings. Currently supported device kinds are `gate` and `ac`.

## Test

`php tests/test.php` uses a fake bus and temporary state, so it never touches a real broker. `find . -name '*.php' -exec php -l {} \;` checks syntax. `python3 tests/http_test.py` launches a local PHP test server with a fake MQTT implementation and exercises OAuth and fulfillment. Live Google account linking, Android Auto and the actual installed MQTT library/broker must still be tested on the target host.

`sudo bash tests/install_test.sh PHP_USER` exercises interrupted setup, public/hidden file deployment, upgrade permissions, and config/state preservation using temporary paths. The HTTP tests also verify sanitized bootstrap failure logging and JSON 503 responses.

Reference: https://developers.home.google.com/cloud-to-cloud/project/authorization ; https://developers.home.google.com/cloud-to-cloud/traits/openclose ; https://developers.home.google.com/cloud-to-cloud/enhancements/secondary-user-verification ; https://developers.home.google.com/cloud-to-cloud/guides/acunit
