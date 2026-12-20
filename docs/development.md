# Development setup

Use a disposable single-site WordPress installation. Keep the database, WordPress configuration, logs, and test mail separate from other sites. See the [compatibility matrix](compatibility.md) for the supported targets and verification status.

## Requirements

- PHP 8.3 or later. PHP 8.5 is recommended for the current development lane. Use 64-bit PHP with mysqli and mysqlnd. Enable OpenSSL for TLS. The Windows development environment also uses mbstring, curl, intl, DOM, XML, and zip.
- Composer 2.11.3 for the reference setup and WP-CLI 2.12.0 for provisioning and smoke checks.
- MariaDB 10.11 or MySQL 8.4 with InnoDB, a dedicated database, and a dedicated fixture user.
- Node 24.23.0 and its bundled npm 11.21.3 for frontend tooling. The PHP Foundation checks run with PHP and Composer.

Run Composer from the plugin root and use the checked-in lockfile. If you use a portable PHAR, invoke it with the same PHP binary you use for your local site.

```sh
composer install
composer test
composer lint
composer compatibility
```

## WordPress fixture

Install a clean WordPress site using a version in the matrix. Set `WP_ENVIRONMENT_TYPE` to `local`, configure a local database endpoint in `wp-config.php`, assign credentials for this fixture database, and expose the development site on loopback. Keep fixture credentials in local runtime configuration. Place the checkout in the site's `wp-content/plugins/appointbridge` directory or link that directory to the checkout.

Run the following from the plugin root with WP-CLI on your PATH. Replace the WordPress path with your fixture path.

```sh
wp --path=/path/to/wordpress core version
wp --path=/path/to/wordpress plugin activate appointbridge
APPOINTBRIDGE_ALLOW_FIXTURES=1 wp --path=/path/to/wordpress eval-file "$PWD/tools/dev/verify-foundation.php"
```

For the database fixture, confirm `SELECT VERSION(), @@default_storage_engine;` returns your configured engine and `InnoDB`. Use a fresh database when reproducing initial install and migration checks. The schema uses the WordPress table prefix followed by `stlabab_`. Keep the WordPress prefix at or below 37 characters.

For TCP, use verified TLS. Set `APPOINTBRIDGE_DB_CA_FILE` in `wp-config.php` to the absolute path of the test CA certificate and match `DB_HOST` to the server certificate's subject alternative name. A connection to `127.0.0.1` uses an IP subject alternative name. For a Unix socket, set `DB_HOST` to the form `localhost:/absolute/path/to/mysql.sock`.

## Native Windows artifacts

These versions reproduce the Windows development tooling. Download into an ignored, project-scoped runtime directory such as `.appointbridge-dev/` and check the publisher's hash or signature before extracting. Use the publisher's instructions if a required system runtime such as the Visual C++ redistributable is missing.

| Artifact | Version and download | Recorded checksum |
| --- | --- | --- |
| PHP NTS x64 | [8.5.13 ZIP](https://downloads.php.net/~windows/releases/archives/php-8.5.13-nts-Win32-vs17-x64.zip) | SHA-256 `4ae6c72bc0ca4f6b8f3e9b107874bae0135699f3aabe6c26a1f6103d040eea97` |
| Composer | [2.11.3 PHAR](https://getcomposer.org/download/2.11.3/composer.phar) | SHA-256 `04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec` |
| Node x64 | [24.23.0 ZIP](https://nodejs.org/dist/v24.23.0/node-v24.23.0-win-x64.zip) | SHA-256 `7f8cb5585b380e593928948c25f94dedea987f5f5a8d51fbbf3b2a1511cc8772` |
| PHP minimum NTS x64 | [8.3.37 ZIP](https://downloads.php.net/~windows/releases/php-8.3.37-nts-Win32-vs16-x64.zip) | SHA-256 `38808a798485e1c0938dfcce7e942131415fc6c7834f83a5a85a4c4edb5539d6` |
| MySQL x64 | [8.4.13.1 ZIP](https://cdn.mysql.com/Downloads/MySQL-8.4/mysql-8.4.13.1-winx64.zip) | Signature verified with Oracle's release key. SHA-256 `b96b13299bd0e74deaf543ae77d7aea5dac57bfae24ae30902d8899912a43382` |
| MariaDB x64 | [10.11.20 ZIP](https://archive.mariadb.org/mariadb-10.11.20/winx64-packages/mariadb-10.11.20-winx64.zip) | SHA-256 `aad30008fd9ce30c12366edc6414920d8596e69d7db94de50c63642a6e2982c3` |
| WordPress | [7.1.5 ZIP](https://wordpress.org/wordpress-7.1.5.zip) | Publisher SHA-1 `d7d004a092a4e8f2b28dc8f4089a11fea9a38807` |
| WP-CLI | [2.12.0 release](https://github.com/wp-cli/wp-cli/releases/tag/v2.12.0) | Use the publisher's checksums for a standalone download. |
| Mailpit x64 | [1.24.1 release](https://github.com/axllent/mailpit/releases/tag/v1.24.1) | Use the publisher's checksums for a standalone download. |

PowerShell's `Get-FileHash -Algorithm SHA256 -LiteralPath <artifact>` computes an archive digest. For the WordPress archive, use the checksum in the [WordPress release archive](https://wordpress.org/download/releases/). MariaDB lists mirrors and hashes in its [release metadata](https://downloads.mariadb.org/rest-api/mariadb/10.11.20/).

Use explicit executable paths or a shell-local PATH for portable PHP and Node. For MariaDB, give the process its own data directory and loopback port. Use the vendor's [MariaDB ZIP instructions](https://mariadb.com/docs/server/server-management/install-and-upgrade-mariadb/installing-mariadb/binary-packages/installing-mariadb-windows-zip-packages) for a fresh installation. If you serve WordPress with PHP's built-in Windows server, use it for single-request smoke checks. Concurrency verification requires separate PHP processes or a multi-worker server.

## Linux and CI

The fixture downloads the official ZIP for the pinned WordPress version and verifies all core checksums before installation. WP-CLI 2.12.0 can truncate long paths when extracting the default tarball.

Use the [Foundation workflow](../.github/workflows/foundation.yml) for the PHP, WordPress, and database versions. On a Linux host with Docker, PHP with ZipArchive, Composer, OpenSSL and WP-CLI, run `DB_IMAGE=mariadb:10.11.20 WP_VERSION=6.9.12 bash tools/ci/wordpress-foundation.sh` to provision and verify a disposable lane. The MySQL lane uses `mysql:8.4.13.1` and WordPress 7.1.5. Use distinct fixture databases and ports when running multiple lanes on one host.

Set `RELEASE_ZIP` to an absolute candidate ZIP path to use the native WordPress installer in either Linux lane. The workflow independently builds and compares two ZIPs and their inventories on each runner. The Foundation fixtures then verify activation, lifecycle and portable booking behavior against the resulting installation. Real transport-fault tests and Playwright/Mailpit verification remain separate fixture commands.

For local email checks, route WordPress test mail to a loopback SMTP catcher such as Mailpit. Disable relay and forwarding, use only synthetic addresses under `.test`, and verify acceptance in the catcher's inbox. Disconnecting the catcher should leave the test site unable to send externally.

## Build the WordPress interfaces

Use Node.js 22 or later and the npm lockfile. Build from the product root.

```sh
npm ci --ignore-scripts
npm run typecheck
npm test
npm run build
composer install --no-dev --classmap-authoritative
```

A production package contains the plugin bootstrap, uninstall entry point, PHP source, blocks, compiled assets, production-only Composer autoloader, WordPress readme and license notices. Use locked dependencies and the release builder from the checkout after `npm ci --ignore-scripts`:

```sh
node tools/build/release.mjs --php /path/to/php --composer /path/to/composer.phar --out-dir dist/candidate
```

The builder compiles assets and Composer autoloading in fresh staging directories. It includes a runtime-only Composer manifest without development dependencies or scripts. Compare ZIP and inventory bytes from two independent builds. Keep the inventory with the candidate and pass its top-level `sha256` value to the fixture launcher. This value hashes the ZIP bytes. A separately computed checksum of the JSON inventory only verifies that JSON file. Install the ZIP with the WordPress plugin installer. WordPress sites do not need Node.js or Composer to use the packaged plugin.

The admin bundle uses WordPress's React runtime. The public form has no React dependency and mounts only when the plugin renders the booking block or shortcode. The native editor preview describes configuration and never mounts a live booking form.

The booking block supports WordPress wide alignment where the theme offers it. For a wider shortcode, place the Shortcode block inside a wide Group block and set the group's content width to suit the page. Both embeds adapt to their containing layout and also work in standard content columns.

## Run browser verification on a local fixture

Use the project-owned loopback WordPress fixture with fictional review data. Build the current frontend and copy the production tree into the fixture before testing. `tools/dev/seed-ui-review.php` is an opt-in WP-CLI helper for an empty fixture. The public verifier expects its four generated page IDs. Keep any review cookies and fixture records in the ignored runtime and protect them from command output.

The desktop runners use locally installed Playwright Core with an existing Chromium-family browser. Set `APPOINTBRIDGE_ALLOW_FIXTURES=1`, `AB_REVIEW_EDGE` to the Edge executable and optionally `AB_REVIEW_SCREENSHOTS` to an authorized private destination. Run `tools/dev/verify-public-browser.mjs` for the complete booking flow and `tools/dev/verify-admin-browser.mjs` and `tools/dev/verify-embed-browser.mjs` for the admin workspace, configuration, pagination and editor. The authenticated paths use privately staged local cookie sessions. The booking lifecycle runner `tools/dev/verify-booking-browser.mjs` accepts optional fixture terminal appointment IDs for completion/no-show verification.

The browser response-loss fixture drops the browser response after a successful upstream booking. Separate native fault tests exercise a database commit acknowledgment lost at the database boundary.

## WordPress REST fixture on Windows

With both project-local database listeners running, use `./tools/dev/start-rest-fixtures.ps1 -Lane All` from PowerShell 7. Use `Floor` for PHP 8.3 with WordPress 6.9.12 and MariaDB, or `Current` for PHP 8.5 with WordPress 7.1.5 and MySQL. The launcher uses the existing project-local runtimes, TLS CA, cached official WordPress ZIPs and database settings. It installs a production dependency copy in a fresh temporary fixture path and uses a random database table prefix. Fixtures use synthetic contacts, no external mail, and loopback-only web servers. The launcher removes its fixture tables and files after verification. If cleanup fails, retain the reported prefix and inspect the fixture ownership marker before recovery.

The suite drives real HTTP and WordPress cookie sessions. Run the standalone booking and fault suites as well for deterministic session ordering and write-by-write rollback coverage. See [booking-engine verification](booking-engine.md).

For installed-package verification, stage the official WordPress ZIP for the chosen lane and the [Twenty Twenty-One 2.9 theme](https://wordpress.org/themes/twentytwentyone/) ZIP as `twentytwentyone.2.9.zip` in `.appointbridge-dev/downloads`. The classic theme SHA-256 is `51d4ac1dcaef18b0e35a1a313bce8115d3aa4ff315bb1143f95c223c38817d8b`. `Latest` uses [WordPress 7.2](https://wordpress.org/wordpress-7.2.zip) as `wordpress-7.2.zip`, with publisher SHA-1 `9f3496c6e1d8f6a7d7fe14fffaf9d67af2cb8e17`. Start the project-local no-relay Mailpit listeners before running the release fixture.

```powershell
$zip = (Resolve-Path 'dist/candidate/appointbridge-0.1.0-rc.2.zip').Path
$sha = (Get-Content -LiteralPath 'dist/candidate/appointbridge-0.1.0-rc.2.inventory.json' -Raw | ConvertFrom-Json).sha256
if ((Get-FileHash -LiteralPath $zip -Algorithm SHA256).Hash -ne $sha) { throw 'ZIP checksum mismatch' }
pwsh -NoProfile -File tools/dev/start-rest-fixtures.ps1 -Lane Floor -ReleaseZip $zip -ReleaseSha256 $sha -Browser -Pagination -Foundation
pwsh -NoProfile -File tools/dev/start-rest-fixtures.ps1 -Lane Latest -ReleaseZip $zip -ReleaseSha256 $sha -Browser -Pagination -Foundation
```

The release launcher creates its own prefix and WordPress installation, checks that the installed file bytes match the ZIP, and runs the lifecycle and public booking against synthetic records. Use a fresh fixture for a demonstration. Capture the receipt, find the reference in Bookings, and review the corresponding local message in Mailpit. For a clean slate rerun the fixture launcher. The teardown removes only the marked temporary tables and home directory. It does not reset another WordPress installation.

Add `-TrafficCron` to a release fixture invocation to exercise native WordPress scheduling. The launcher checks that a due receipt stays queued during normal traffic while Cron is disabled. It then enables traffic-triggered Cron on that temporary site and verifies a real loopback request to `wp-cron.php`, mail acceptance in Mailpit, a retention pass and recurrence of both events.

The installed-package browser suite uses Edge by default. To verify a second engine, set a project-local `PLAYWRIGHT_BROWSERS_PATH` and use the CLI for the existing fixture's Playwright Core version to install Firefox and WebKit there. Set `AB_RELEASE_BROWSER` to `firefox` or `webkit` before running the release launcher. Unset it to restore Edge. The engine option applies to the installed-package browser suite. The dedicated administration and pagination suites retain their Edge configuration. Playwright WebKit results establish engine coverage under Playwright.
