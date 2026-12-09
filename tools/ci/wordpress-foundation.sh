#!/usr/bin/env bash
set -euo pipefail

case "${DB_IMAGE:-}" in
  'mariadb:10.11.20') db_client=mariadb ;;
  'mysql:8.4.13.1') db_client=mysql ;;
  *) echo 'Choose a supported fixture image.' >&2; exit 2 ;;
esac

: "${WP_VERSION:?Set the exact WordPress fixture version.}"
repo="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
release_zip=""
if [[ -n ${RELEASE_ZIP:-} ]]; then
  if [[ $RELEASE_ZIP != *.zip || ! -f $RELEASE_ZIP || ! -r $RELEASE_ZIP ]]; then
    echo 'RELEASE_ZIP must be a readable local ZIP file.' >&2
    exit 2
  fi
  release_zip="$(realpath -e -- "$RELEASE_ZIP")"
fi
fixture="$(mktemp -d)"
label="appointbridge-ci-$(openssl rand -hex 6)"
container=""
trap 'if [[ -n $container ]]; then docker rm -fv "$container" >/dev/null 2>&1 || true; fi; rm -rf -- "$fixture"' EXIT

mkdir -p "$fixture/tls" "$fixture/wordpress"
openssl req -x509 -newkey rsa:2048 -nodes -days 2 \
  -subj '/CN=AppointBridge CI CA' -keyout "$fixture/ca-key.pem" -out "$fixture/tls/ca.pem" 2>/dev/null
openssl req -newkey rsa:2048 -nodes -subj '/CN=localhost' \
  -keyout "$fixture/tls/server-key.pem" -out "$fixture/leaf.csr" 2>/dev/null
printf '%s\n' 'subjectAltName=DNS:localhost,IP:127.0.0.1' 'extendedKeyUsage=serverAuth' > "$fixture/ext.cnf"
openssl x509 -req -days 2 -sha256 -in "$fixture/leaf.csr" \
  -CA "$fixture/tls/ca.pem" -CAkey "$fixture/ca-key.pem" -CAcreateserial \
  -out "$fixture/tls/server.pem" -extfile "$fixture/ext.cnf" 2>/dev/null
# Only the disposable database container can access these mounted test files.
chmod a+r "$fixture/tls/"*.pem

export MYSQL_ROOT_PASSWORD="$(openssl rand -hex 24)"
export MYSQL_DATABASE=appointbridge_dev MYSQL_USER=appointbridge_dev
export MYSQL_PASSWORD="$(openssl rand -hex 24)"
export APPOINTBRIDGE_CI_ADMIN="$(openssl rand -hex 24)"
export APPOINTBRIDGE_CI_CA="$fixture/tls/ca.pem"
container="$(docker run --detach --name "$label" --publish 127.0.0.1::3306 \
  --env MYSQL_ROOT_PASSWORD --env MYSQL_DATABASE --env MYSQL_USER --env MYSQL_PASSWORD \
  --volume "$fixture/tls:/fixture-tls:ro" "$DB_IMAGE" \
  --ssl-ca=/fixture-tls/ca.pem --ssl-cert=/fixture-tls/server.pem --ssl-key=/fixture-tls/server-key.pem)"

for _ in $(seq 1 45); do
  if docker exec --env MYSQL_PWD="$MYSQL_PASSWORD" "$label" "$db_client" --protocol=tcp -h 127.0.0.1 -u "$MYSQL_USER" "$MYSQL_DATABASE" -e 'SELECT 1' >/dev/null 2>&1; then
    break
  fi
  sleep 2
done
docker exec --env MYSQL_PWD="$MYSQL_PASSWORD" "$label" "$db_client" --protocol=tcp -h 127.0.0.1 -u "$MYSQL_USER" "$MYSQL_DATABASE" -e 'SELECT VERSION(), @@default_storage_engine'
export APPOINTBRIDGE_CI_DB_HOST="$(docker port "$label" 3306/tcp)"

cd "$fixture/wordpress"
# The WP-CLI 2.12.0 tar extractor can truncate long paths in WordPress core.
wp core download "https://wordpress.org/wordpress-${WP_VERSION}.zip"
wp core verify-checksums --version="$WP_VERSION"
cat > wp-config.php <<'PHP'
<?php
define('DB_NAME', getenv('MYSQL_DATABASE'));
define('DB_USER', getenv('MYSQL_USER'));
define('DB_PASSWORD', getenv('MYSQL_PASSWORD'));
define('DB_HOST', getenv('APPOINTBRIDGE_CI_DB_HOST'));
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
define('WP_ENVIRONMENT_TYPE', 'local');
define('WP_HOME', 'http://127.0.0.1:8089');
define('WP_SITEURL', WP_HOME);
define('DISABLE_WP_CRON', true);
define('APPOINTBRIDGE_DB_CA_FILE', getenv('APPOINTBRIDGE_CI_CA'));
$table_prefix = 'wp_';
if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}
require ABSPATH . 'wp-settings.php';
PHP
cat > "$fixture/install.php" <<'PHP'
<?php
define('WP_INSTALLING', true);
require $argv[1] . '/wp-load.php';
require ABSPATH . 'wp-admin/includes/upgrade.php';
add_filter('pre_wp_mail', '__return_false', PHP_INT_MAX);
wp_install('AppointBridge Fixture', 'fixture_admin', 'admin@example.test', false, '', getenv('APPOINTBRIDGE_CI_ADMIN'));
exit(is_blog_installed() ? 0 : 1);
PHP
php "$fixture/install.php" "$fixture/wordpress"

plugin="$fixture/wordpress/wp-content/plugins/appointbridge"
if [[ -n $release_zip ]]; then
  wp plugin install "$release_zip"
else
  # Keep source-only lifecycle verification available for local CLI runs.
  mkdir -p "$plugin"
  cp "$repo"/{appointbridge.php,uninstall.php,readme.txt,composer.json,composer.lock} "$plugin/"
  cp -R "$repo/src" "$repo/blocks" "$plugin/"
  COMPOSER_ROOT_VERSION=0.1.0 composer --working-dir="$plugin" install --no-dev --no-interaction --classmap-authoritative
fi
wp plugin activate appointbridge
APPOINTBRIDGE_ALLOW_FIXTURES=1 wp eval-file "$repo/tools/dev/verify-foundation.php"

# Keep a fictional row to distinguish retention from schema recreation.
wp eval 'global $wpdb; if (false === $wpdb->insert("wp_stlabab_services", ["name" => "Fictional Consultation", "description" => "CI retention fixture", "duration_minutes" => 45, "active" => 1, "created_utc" => "2030-01-01 00:00:00", "updated_utc" => "2030-01-01 00:00:00"])) { exit(2); }'
wp plugin deactivate appointbridge
wp plugin uninstall appointbridge --skip-delete
wp eval 'global $wpdb; if ("Fictional Consultation" !== $wpdb->get_var("SELECT name FROM wp_stlabab_services LIMIT 1") || !get_role("administrator")->has_cap("appointbridge_manage_bookings")) { exit(2); }'
wp plugin activate appointbridge
wp option update appointbridge_purge_on_uninstall 1
wp plugin deactivate appointbridge
wp plugin uninstall appointbridge --skip-delete
wp eval 'global $wpdb; if (get_option("appointbridge_schema_version") || get_role("administrator")->has_cap("appointbridge_manage_bookings") || "0" !== (string)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s", "wp_stlabab_services")) || !$wpdb->get_var("SELECT ID FROM wp_users LIMIT 1")) { exit(2); }'
wp plugin activate appointbridge
APPOINTBRIDGE_ALLOW_FIXTURES=1 wp eval-file "$repo/tools/dev/verify-foundation.php"

# Run the standalone verifier with the production autoloader from this fixture.
booking_fixture="$fixture/booking"
mkdir -p "$booking_fixture/tools/dev"
cp "$repo/tools/dev/verify-booking.php" "$booking_fixture/tools/dev/"
ln -s "$plugin/vendor" "$booking_fixture/vendor"
APPOINTBRIDGE_ALLOW_FIXTURES=1 \
  AB_BOOKING_DB_HOST="$APPOINTBRIDGE_CI_DB_HOST" \
  AB_BOOKING_DB_CA="$APPOINTBRIDGE_CI_CA" \
  AB_BOOKING_DB_USER="$MYSQL_USER" \
  AB_BOOKING_DB_PASSWORD="$MYSQL_PASSWORD" \
  php "$booking_fixture/tools/dev/verify-booking.php"
