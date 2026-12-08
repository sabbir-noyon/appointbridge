<?php
/**
 * Disposable WordPress install, HTTP router and database cleanup for REST tests.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

use SabbirTechLabs\AppointBridge\Capabilities;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Endpoint;
use SabbirTechLabs\AppointBridge\Infrastructure\WordPress\Operations;

requireFixtureEnvironment();

if ('cli-server' === PHP_SAPI) {
	return routeFixtureRequest();
}

$action = $argv[1] ?? '';
if (!in_array($action, ['setup', 'cleanup', 'retain', 'purge'], true)) {
	exit(2);
}

ob_start();
try {
	$prefix = (string) getenv('AB_REST_PREFIX');
	$site = fixtureSite();
	$db = openFixtureDatabase($site);
	try {
		if ('setup' === $action) {
			if (fixtureTableNames($db, $prefix)) {
				throw new RuntimeException('Fixture tables already exist.');
			}
			writeFixtureOwnership($site, $prefix);
			writeFixtureConfig($site);
			$sessions = installFixture($site, $prefix);
		} elseif ('cleanup' === $action) {
			removeFixture($site, $db, $prefix);
		} else {
			verifyFixtureLifecycle($site, $prefix, 'purge' === $action);
		}
	} finally {
		$db->close();
	}
	ob_end_clean();
	if (isset($sessions)) {
		echo json_encode($sessions, JSON_THROW_ON_ERROR), PHP_EOL;
	} elseif (in_array($action, ['retain', 'purge'], true)) {
		echo "PASS WordPress uninstall $action.\n";
	}
} catch (Throwable $failure) {
	if (ob_get_level() > 0) {
		ob_end_clean();
	}
	fwrite(STDERR, "REST fixture $action failed.\n");
	exit(1);
}

function requireFixtureEnvironment(): void {
	$prefix = getenv('AB_REST_PREFIX');
	$url = getenv('AB_REST_URL');
	if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true) ||
		'1' !== getenv('APPOINTBRIDGE_ALLOW_FIXTURES') ||
		!is_string($prefix) || !preg_match('/\Aabrest_[a-f0-9]{12}_\z/D', $prefix) ||
		!is_string($url) || !preg_match('~\Ahttp://127\.0\.0\.1:[1-9][0-9]{0,4}\z~D', $url) ||
		!in_array(getenv('AB_REST_DB_HOST'), ['127.0.0.1:18431', '127.0.0.1:18435'], true) ||
		!preg_match('/\A[a-f0-9]{32}\z/D', (string) getenv('AB_REST_OWNER'))
	) {
		exit(2);
	}
}

function fixtureSite(): string {
	$site = realpath((string) getenv('AB_REST_SITE_PATH'));
	if (false === $site || 'wordpress' !== basename($site) || !is_file($site . '/wp-load.php')) {
		throw new RuntimeException('WordPress fixture files are unavailable.');
	}
	return $site;
}

function routeFixtureRequest(): bool {
	$site = fixtureSite();
	$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
	if ('/__appointbridge_fixture_' . getenv('AB_REST_PREFIX') === $path) {
		header('Content-Type: text/plain');
		echo getenv('AB_REST_PREFIX');
		return true;
	}
	$requested = realpath($site . '/' . ltrim(rawurldecode((string) $path), '/'));
	if (false !== $requested && str_starts_with($requested, $site . DIRECTORY_SEPARATOR) && is_file($requested)) {
		return false;
	}
	$_SERVER['SCRIPT_NAME'] = '/index.php';
	$_SERVER['SCRIPT_FILENAME'] = $site . '/index.php';
	$_SERVER['PHP_SELF'] = '/index.php';
	require $site . '/index.php';
	return true;
}

function openFixtureDatabase(string $site): Connection {
	require_once $site . '/wp-content/plugins/appointbridge/vendor/autoload.php';
	return Connection::open(
		Endpoint::parse((string) getenv('AB_REST_DB_HOST'), (string) getenv('AB_REST_DB_CA')),
		'appointbridge_dev',
		'appointbridge_dev',
		(string) getenv('AB_REST_DB_PASSWORD')
	);
}

function fixtureTableNames(Connection $db, string $prefix): array {
	return array_column($db->select(
		'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LEFT(TABLE_NAME, ?) = ?',
		[strlen($prefix), $prefix]
	), 'TABLE_NAME');
}

function writeFixtureOwnership(string $site, string $prefix): void {
	$handle = fopen(dirname($site) . '/fixture-owner', 'x');
	if (false === $handle) {
		throw new RuntimeException('Could not reserve a fresh fixture.');
	}
	try {
		$marker = $prefix . getenv('AB_REST_OWNER');
		if (strlen($marker) !== fwrite($handle, $marker)) {
			throw new RuntimeException('Could not record the fixture owner.');
		}
	} finally {
		fclose($handle);
	}
}

function removeFixture(string $site, Connection $db, string $prefix): void {
	$file = dirname($site) . '/fixture-owner';
	if (!is_file($file)) {
		return;
	}
	if (!hash_equals($prefix . getenv('AB_REST_OWNER'), (string) file_get_contents($file))) {
		throw new RuntimeException('Fixture ownership could not be verified.');
	}
	$tables = fixtureTableNames($db, $prefix);
	foreach ($tables as $table) {
		if (!str_starts_with($table, $prefix) || !preg_match('/\A[a-zA-Z0-9_]{1,64}\z/D', $table)) {
			throw new RuntimeException('Unexpected fixture table name.');
		}
	}
	foreach ($tables as $table) {
		$db->execute(sprintf('DROP TABLE `%s`', $table));
	}
	if (fixtureTableNames($db, $prefix)) {
		throw new RuntimeException('Fixture cleanup left tables behind.');
	}
}

function verifyFixtureLifecycle(string $site, string $prefix, bool $purge): void {
	$ownerFile = dirname($site) . '/fixture-owner';
	if (!is_file($ownerFile) || !hash_equals($prefix . getenv('AB_REST_OWNER'), (string) file_get_contents($ownerFile))) {
		throw new RuntimeException('Fixture ownership could not be verified.');
	}

	require $site . '/wp-load.php';
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	if ('local' !== wp_get_environment_type() || $prefix !== $GLOBALS['wpdb']->prefix || !is_blog_installed()) {
		throw new RuntimeException('Use the isolated fixture WordPress installation.');
	}
	$entry = 'appointbridge/appointbridge.php';
	$businessOption = 'appointbridge_business_name';
	$schemaOption = 'appointbridge_schema_version';
	if (!is_plugin_active($entry) || false === get_option($schemaOption)) {
		throw new RuntimeException('Fixture plugin is not active.');
	}
	Operations::schedule();
	Operations::schedule();
	verifyFixtureSchedules(1);
	update_option($businessOption, 'Fictional fixture business');
	update_option('appointbridge_purge_on_uninstall', $purge ? '1' : '0');
	deactivate_plugins($entry);
	verifyFixtureSchedules(0);
	uninstall_plugin($entry);

	$role = get_role('administrator');
	if ($purge) {
		if (false !== get_option($businessOption) || false !== get_option($schemaOption)
			|| false !== get_option('appointbridge_purge_on_uninstall') || $role->has_cap(Capabilities::MANAGE_BOOKINGS)
			|| !get_user_by('login', 'ab_admin')
		) {
			throw new RuntimeException('Purge did not respect the fixture ownership boundary.');
		}
		return;
	}
	if ('Fictional fixture business' !== get_option($businessOption) || false === get_option($schemaOption)
		|| !$role->has_cap(Capabilities::MANAGE_BOOKINGS) || is_wp_error(activate_plugin($entry))
	) {
		throw new RuntimeException('Default WordPress uninstall did not retain plugin data.');
	}
	verifyFixtureSchedules(1);
}

function verifyFixtureSchedules(int $expected): void {
	$hooks = ['appointbridge_process_notifications' => 0, 'appointbridge_process_retention' => 0];
	foreach (_get_cron_array() as $events) {
		foreach ($hooks as $hook => $count) {
			$hooks[$hook] = $count + count($events[$hook] ?? []);
		}
	}
	if ([$expected, $expected] !== array_values($hooks)) {
		throw new RuntimeException('Phase 4 fixture schedules were duplicated or not removed.');
	}
}

function writeFixtureConfig(string $site): void {
	$config = <<<'PHP'
<?php
define('DB_NAME', 'appointbridge_dev');
define('DB_USER', 'appointbridge_dev');
define('DB_PASSWORD', getenv('AB_REST_DB_PASSWORD'));
$relay = getenv('AB_REST_PLUGIN_DB_HOST');
if ($relay && !preg_match('~\A127\.0\.0\.1:[1-9][0-9]{0,4}\z~D', $relay)) {
	exit(2);
}
define('DB_HOST', $relay ?: getenv('AB_REST_DB_HOST'));
define('WP_CACHE', (bool) $relay);
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
define('APPOINTBRIDGE_DB_CA_FILE', getenv('AB_REST_DB_CA'));
define('WP_HOME', getenv('AB_REST_URL'));
define('WP_SITEURL', WP_HOME);
define('COOKIEHASH', md5(WP_SITEURL));
define('WP_ENVIRONMENT_TYPE', 'local');
define('DISABLE_WP_CRON', true);
define('AUTOMATIC_UPDATER_DISABLED', true);
define('WP_HTTP_BLOCK_EXTERNAL', true);
define('DISALLOW_FILE_EDIT', true);
define('DISALLOW_FILE_MODS', true);
foreach (['AUTH_KEY','SECURE_AUTH_KEY','LOGGED_IN_KEY','NONCE_KEY','AUTH_SALT','SECURE_AUTH_SALT','LOGGED_IN_SALT','NONCE_SALT'] as $key) {
	define($key, hash_hmac('sha256', $key, getenv('AB_REST_OWNER')));
}
$table_prefix = getenv('AB_REST_PREFIX');
require_once ABSPATH . 'wp-settings.php';
PHP;
	// The optional second fixture worker sends only the owned AppointBridge
	// session through the relay. WordPress keeps its ordinary direct wpdb.
	$coreDatabase = <<<'PHP'
<?php
require_once ABSPATH . WPINC . '/class-wpdb.php';
$GLOBALS['wpdb'] = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, getenv('AB_REST_DB_HOST'));
PHP;
	$mu = $site . '/wp-content/mu-plugins';
	if (!mkdir($mu) || false === file_put_contents($mu . '/fixture-no-mail.php', "<?php\nadd_filter('pre_wp_mail', '__return_false', PHP_INT_MAX);\n")
		|| false === file_put_contents($site . '/wp-content/advanced-cache.php', $coreDatabase)
		|| false === file_put_contents(dirname($site) . '/wp-config.php', $config)
	) {
		throw new RuntimeException('Could not configure the fixture.');
	}
}

function installFixture(string $site, string $prefix): array {
	define('WP_INSTALLING', true);
	require $site . '/wp-load.php';
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	require_once ABSPATH . 'wp-admin/includes/plugin.php';

	add_filter('pre_wp_mail', '__return_false', PHP_INT_MAX);
	if ('local' !== wp_get_environment_type() || $prefix !== $GLOBALS['wpdb']->prefix || is_blog_installed()) {
		throw new RuntimeException('A fresh local WordPress instance is required.');
	}

	$installation = wp_install('AppointBridge REST Fixture', 'ab_admin', 'admin@example.test', false, '', bin2hex(random_bytes(24)));
	wp_installing(false);
	$privacyId = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Fixture Privacy Notice', 'post_content' => 'Synthetic booking fixture data is used only for integration verification.'], true);
	if (is_wp_error($privacyId) || !$privacyId) {
		throw new RuntimeException('Could not configure the synthetic privacy notice.');
	}
	update_option('wp_page_for_privacy_policy', $privacyId);
	$activation = activate_plugin('appointbridge/appointbridge.php');
	if (is_wp_error($activation) || !is_plugin_active('appointbridge/appointbridge.php')) {
		throw new RuntimeException('Could not activate AppointBridge in the fixture.');
	}
	$GLOBALS['wp_rewrite']->set_permalink_structure('/%postname%/');
	flush_rewrite_rules(false);

	$sessions = ['admin' => fixtureSession((int) $installation['user_id'])];
	$accounts = [
		'bookings' => Capabilities::MANAGE_BOOKINGS,
		'customers' => Capabilities::VIEW_CUSTOMERS,
		'none' => null,
	];
	foreach ($accounts as $label => $capability) {
		$userId = wp_create_user('ab_' . $label, bin2hex(random_bytes(24)), $label . '@example.test');
		if (!is_int($userId) || $userId < 1) {
			throw new RuntimeException('Could not create a synthetic fixture user.');
		}
		$user = new WP_User($userId);
		$user->set_role('subscriber');
		if (null !== $capability) {
			$user->add_cap($capability);
		}
		$sessions[$label] = fixtureSession($userId);
	}
	return $sessions;
}

function fixtureSession(int $userId): array {
	$expires = time() + 1800;
	$token = WP_Session_Tokens::get_instance($userId)->create($expires);
	$cookie = wp_generate_auth_cookie($userId, $expires, 'logged_in', $token);
	$_COOKIE[LOGGED_IN_COOKIE] = $cookie;
	wp_set_current_user($userId);
	return [
		'cookie' => LOGGED_IN_COOKIE . '=' . rawurlencode($cookie),
		'adminCookie' => AUTH_COOKIE . '=' . rawurlencode(wp_generate_auth_cookie($userId, $expires, 'auth', $token)),
		'nonce' => wp_create_nonce('wp_rest'),
	];
}
